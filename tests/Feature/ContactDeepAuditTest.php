<?php

namespace Tests\Feature;

use App\Models\Tenant;
use App\Models\User;
use App\Models\Contact;
use App\Models\ContactActivity;
use App\Models\Deal;
use App\Models\Appointment;
use App\Models\BookingLink;
use App\Models\StaffMember;
use App\Models\CrmIntegration;
use App\Models\CrmSyncLog;
use App\Services\GoogleSheetsService;
use App\Services\CRM\HubSpotDriver;
use App\Services\CRM\SalesforceDriver;
use App\Services\CRM\ZohoDriver;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ContactDeepAuditTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;
    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create(['company_name' => 'Acme Global Ventures']);
        $this->user = User::create([
            'tenant_id' => $this->tenant->id,
            'first_name' => 'Alice',
            'last_name' => 'TenantAdmin',
            'email' => 'alice@acmeglobal.com',
            'password' => bcrypt('password123'),
        ]);

        putenv('HUBSPOT_CLIENT_ID=mock_hs_id');
        putenv('HUBSPOT_CLIENT_SECRET=mock_hs_secret');
        putenv('SALESFORCE_CLIENT_ID=mock_sf_id');
        putenv('SALESFORCE_CLIENT_SECRET=mock_sf_secret');
        putenv('ZOHO_CLIENT_ID=mock_zoho_id');
        putenv('ZOHO_CLIENT_SECRET=mock_zoho_secret');
    }

    protected function tearDown(): void
    {
        putenv('HUBSPOT_CLIENT_ID');
        putenv('HUBSPOT_CLIENT_SECRET');
        putenv('SALESFORCE_CLIENT_ID');
        putenv('SALESFORCE_CLIENT_SECRET');
        putenv('ZOHO_CLIENT_ID');
        putenv('ZOHO_CLIENT_SECRET');

        parent::tearDown();
    }

    /**
     * 1. Test creating contact with full fields, company_name accessor/mutator and initial activity.
     */
    public function test_tenant_can_create_contact_with_full_fields_and_activity_logged(): void
    {
        $payload = [
            'first_name' => 'Michael',
            'last_name' => 'Scott',
            'email' => 'michael.scott@dundermifflin.com',
            'phone' => '+15551234567',
            'company_name' => 'Dunder Mifflin',
            'lifecycle_stage' => 'lead',
            'tags' => ['vip', 'enterprise'],
            'custom_fields' => ['preferred_branch' => 'Scranton'],
        ];

        $res = $this->actingAs($this->user)->postJson('/api/contacts', $payload);

        $res->assertStatus(201)
            ->assertJson([
                'message' => 'Contact created successfully.',
                'merged' => false,
            ]);

        $contactId = $res->json('contact.id');
        $this->assertNotNull($contactId);

        $this->assertDatabaseHas('contacts', [
            'id' => $contactId,
            'tenant_id' => $this->tenant->id,
            'first_name' => 'Michael',
            'last_name' => 'Scott',
            'email' => 'michael.scott@dundermifflin.com',
            'phone' => '+15551234567',
            'lifecycle_stage' => 'lead',
        ]);

        // Verify company_name is stored in custom_fields and accessible
        $contact = Contact::find($contactId);
        $this->assertEquals('Dunder Mifflin', $contact->company_name);
        $this->assertContains('vip', $contact->tags);

        // Verify activity timeline has creation entry
        $this->assertDatabaseHas('contact_activities', [
            'contact_id' => $contactId,
            'type' => 'system',
            'description' => 'Contact record created.',
        ]);
    }

    /**
     * 2. Test listing contacts with pagination, search, and stage filtering.
     */
    public function test_tenant_can_list_search_and_filter_contacts(): void
    {
        Contact::create([
            'tenant_id' => $this->tenant->id,
            'first_name' => 'Jim',
            'last_name' => 'Halpert',
            'email' => 'jim@dunder.com',
            'phone' => '+15550000001',
            'lifecycle_stage' => 'opportunity',
        ]);

        Contact::create([
            'tenant_id' => $this->tenant->id,
            'first_name' => 'Pam',
            'last_name' => 'Beesly',
            'email' => 'pam@dunder.com',
            'phone' => '+15550000002',
            'lifecycle_stage' => 'customer',
        ]);

        Contact::create([
            'tenant_id' => $this->tenant->id,
            'first_name' => 'Dwight',
            'last_name' => 'Schrute',
            'email' => 'dwight@schrute-farms.com',
            'phone' => '+15550000003',
            'lifecycle_stage' => 'opportunity',
        ]);

        // List all
        $resAll = $this->actingAs($this->user)->getJson('/api/contacts');
        $resAll->assertStatus(200)
            ->assertJsonPath('total', 3);

        // Search by name
        $resSearch = $this->actingAs($this->user)->getJson('/api/contacts?search=Dwight');
        $resSearch->assertStatus(200)
            ->assertJsonPath('total', 1)
            ->assertJsonPath('contacts.0.email', 'dwight@schrute-farms.com');

        // Filter by stage
        $resStage = $this->actingAs($this->user)->getJson('/api/contacts?stage=opportunity');
        $resStage->assertStatus(200)
            ->assertJsonPath('total', 2);
    }

    /**
     * 3. Test viewing contact details with deals, appointments, and activities.
     */
    public function test_tenant_can_view_contact_detail_with_deals_appointments_and_activities(): void
    {
        $contact = Contact::create([
            'tenant_id' => $this->tenant->id,
            'first_name' => 'Stanley',
            'last_name' => 'Hudson',
            'email' => 'stanley@dunder.com',
            'company_name' => 'Hudson Crosswords',
            'lifecycle_stage' => 'customer',
        ]);

        // Add Deal
        $deal = Deal::create([
            'tenant_id' => $this->tenant->id,
            'contact_id' => $contact->id,
            'title' => 'Crossword Magazine Retainer',
            'amount' => 45000.00,
            'stage' => 'Won',
            'pipeline_stage_order' => 5,
        ]);

        // Add Staff & BookingLink for appointment
        $staff = StaffMember::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Phyllis Vance',
            'email' => 'phyllis@dunder.com',
        ]);

        $bookingLink = BookingLink::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Paper Supply Consultation',
            'slug' => 'consult-phyllis-' . uniqid(),
            'duration' => 30,
        ]);

        $appointment = Appointment::create([
            'tenant_id' => $this->tenant->id,
            'contact_id' => $contact->id,
            'staff_id' => $staff->id,
            'booking_link_id' => $bookingLink->id,
            'start_time' => Carbon::now()->addDays(2),
            'end_time' => Carbon::now()->addDays(2)->addMinutes(30),
            'status' => 'confirmed',
            'meeting_link' => 'https://meet.google.com/xyz-abc',
        ]);

        // Add an activity
        ContactActivity::create([
            'tenant_id' => $this->tenant->id,
            'contact_id' => $contact->id,
            'type' => 'note',
            'description' => 'Client requested annual volume discount.',
            'created_by' => $this->user->id,
        ]);

        $res = $this->actingAs($this->user)->getJson("/api/contacts/{$contact->id}");

        $res->assertStatus(200)
            ->assertJsonPath('contact.id', $contact->id)
            ->assertJsonPath('contact.company_name', 'Hudson Crosswords')
            ->assertJsonCount(1, 'deals')
            ->assertJsonPath('deals.0.title', 'Crossword Magazine Retainer')
            ->assertJsonCount(1, 'appointments')
            ->assertJsonPath('appointments.0.meeting_link', 'https://meet.google.com/xyz-abc')
            ->assertJsonCount(1, 'activities')
            ->assertJsonPath('activities.0.description', 'Client requested annual volume discount.');
    }

    /**
     * 4. Test updating contact fields and logging lifecycle stage change.
     */
    public function test_tenant_can_update_contact_including_company_and_triggers_lifecycle_activity(): void
    {
        $contact = Contact::create([
            'tenant_id' => $this->tenant->id,
            'first_name' => 'Andy',
            'last_name' => 'Bernard',
            'email' => 'andy@cornell.edu',
            'phone' => '+15559998888',
            'company_name' => 'Cornell Alumni',
            'lifecycle_stage' => 'lead',
        ]);

        $updatePayload = [
            'first_name' => 'Andrew',
            'last_name' => 'Bernard',
            'company_name' => 'Dunder Mifflin Scranton',
            'lifecycle_stage' => 'customer',
            'tags' => ['sales', 'cornell'],
        ];

        $res = $this->actingAs($this->user)->putJson("/api/contacts/{$contact->id}", $updatePayload);

        $res->assertStatus(200)
            ->assertJsonPath('contact.first_name', 'Andrew')
            ->assertJsonPath('contact.company_name', 'Dunder Mifflin Scranton')
            ->assertJsonPath('contact.lifecycle_stage', 'customer');

        // Check activity logged for lifecycle change
        $this->assertDatabaseHas('contact_activities', [
            'contact_id' => $contact->id,
            'type' => 'lifecycle_change',
        ]);
    }

    /**
     * 5. Test appending timeline note.
     */
    public function test_tenant_can_add_timeline_note_to_contact(): void
    {
        $contact = Contact::create([
            'tenant_id' => $this->tenant->id,
            'first_name' => 'Kelly',
            'last_name' => 'Kapoor',
            'email' => 'kelly@dunder.com',
        ]);

        $res = $this->actingAs($this->user)->postJson("/api/contacts/{$contact->id}/notes", [
            'note' => 'Kelly discussed customer support turnaround times.',
        ]);

        $res->assertStatus(201)
            ->assertJsonPath('activity.description', 'Kelly discussed customer support turnaround times.')
            ->assertJsonPath('activity.type', 'note');

        $this->assertDatabaseHas('contact_activities', [
            'contact_id' => $contact->id,
            'type' => 'note',
            'description' => 'Kelly discussed customer support turnaround times.',
        ]);
    }

    /**
     * 6. Test muting and unmuting contact in Shared Inbox.
     */
    public function test_tenant_can_mute_and_unmute_contact(): void
    {
        $contact = Contact::create([
            'tenant_id' => $this->tenant->id,
            'first_name' => 'Ryan',
            'last_name' => 'Howard',
            'email' => 'ryan@wuphf.com',
            'is_muted' => false,
        ]);

        // Mute
        $resMute = $this->actingAs($this->user)->putJson("/api/contacts/{$contact->id}/mute", [
            'is_muted' => true,
        ]);

        $resMute->assertStatus(200)
            ->assertJsonPath('is_muted', true);

        $this->assertTrue(Contact::find($contact->id)->is_muted);

        // Unmute
        $resUnmute = $this->actingAs($this->user)->putJson("/api/contacts/{$contact->id}/mute", [
            'is_muted' => false,
        ]);

        $resUnmute->assertStatus(200)
            ->assertJsonPath('is_muted', false);

        $this->assertFalse(Contact::find($contact->id)->is_muted);
    }

    /**
     * 7. Test contact deduplication & auto-merging vs keep_separate.
     */
    public function test_store_contact_merges_by_default_and_respects_keep_separate(): void
    {
        $original = Contact::create([
            'tenant_id' => $this->tenant->id,
            'first_name' => 'Toby',
            'last_name' => 'Flenderson',
            'email' => 'toby@hr.com',
            'phone' => '+15553334444',
            'tags' => ['hr'],
            'custom_fields' => ['department' => 'HR'],
        ]);

        // 1. Create with matching email - should auto-merge by default
        $mergeRes = $this->actingAs($this->user)->postJson('/api/contacts', [
            'email' => 'toby@hr.com',
            'company_name' => 'Costa Rica Yoga Retreat',
            'tags' => ['remote'],
            'custom_fields' => ['status' => 'away'],
        ]);

        $mergeRes->assertStatus(200)
            ->assertJsonPath('merged', true)
            ->assertJsonPath('contact.id', $original->id);

        $merged = Contact::find($original->id);
        $this->assertEquals('Costa Rica Yoga Retreat', $merged->company_name);
        $this->assertContains('hr', $merged->tags);
        $this->assertContains('remote', $merged->tags);
        $this->assertEquals('HR', $merged->custom_fields['department']);
        $this->assertEquals('away', $merged->custom_fields['status']);

        // 2. Create with matching email and keep_separate = true
        $keepRes = $this->actingAs($this->user)->postJson('/api/contacts', [
            'email' => 'toby@hr.com',
            'first_name' => 'Toby Duplicate',
            'keep_separate' => true,
        ]);

        $keepRes->assertStatus(201)
            ->assertJsonPath('merged', false);

        $newId = $keepRes->json('contact.id');
        $this->assertNotEquals($original->id, $newId);
        $this->assertEquals(2, Contact::where('email', 'toby@hr.com')->count());
    }

    /**
     * 8. Test JSON bulk array import with merge strategy.
     */
    public function test_json_bulk_import_with_merge_strategy(): void
    {
        $existing = Contact::create([
            'tenant_id' => $this->tenant->id,
            'first_name' => 'Oscar',
            'last_name' => 'Martinez',
            'email' => 'oscar@dunder.com',
            'tags' => ['accounting'],
        ]);

        $payload = [
            'duplicate_strategy' => 'merge',
            'contacts' => [
                [
                    'first_name' => 'Oscar',
                    'last_name' => 'Martinez',
                    'email' => 'oscar@dunder.com',
                    'company_name' => 'Dunder Accounting',
                    'tags' => ['cpa', 'accounting'],
                ],
                [
                    'first_name' => 'Kevin',
                    'last_name' => 'Malone',
                    'email' => 'kevin@chili.com',
                    'phone' => '+15554445555',
                    'company_name' => 'Chili Lovers LLC',
                    'lifecycle_stage' => 'opportunity',
                    'tags' => 'accounting,chili',
                ],
            ]
        ];

        $res = $this->actingAs($this->user)->postJson('/api/contacts/import', $payload);

        $res->assertStatus(200)
            ->assertJson([
                'imported' => 1,
                'merged' => 1,
            ]);

        $updatedOscar = Contact::find($existing->id);
        $this->assertEquals('Dunder Accounting', $updatedOscar->company_name);
        $this->assertContains('cpa', $updatedOscar->tags);

        $kevin = Contact::where('email', 'kevin@chili.com')->first();
        $this->assertNotNull($kevin);
        $this->assertEquals('Kevin', $kevin->first_name);
        $this->assertEquals('Chili Lovers LLC', $kevin->company_name);
        $this->assertContains('chili', $kevin->tags);
    }

    /**
     * 9. Test CSV file upload import with UTF-8 BOM, aliases, and duplicate strategies.
     */
    public function test_csv_file_upload_import_with_merge_and_keep_strategies(): void
    {
        Contact::create([
            'tenant_id' => $this->tenant->id,
            'first_name' => 'Creed',
            'last_name' => 'Bratton',
            'email' => 'creed@quabity.com',
            'tags' => ['qa'],
        ]);

        // 1. Test CSV with BOM and custom header capitalization ("First Name", "Email Address", "Company")
        $csvContent = "\xEF\xBB\xBF" .
            "First Name,Last Name,Email Address,Phone Number,Company,Lifecycle Stage,Tags\n" .
            "Creed,Bratton,creed@quabity.com,+15557778888,Quabity Assuance,customer,\"qa,guitar\"\n" .
            "Meredith,Palmer,meredith@supplier.com,+15559990000,Supplier Relations,subscriber,purchasing\n";

        $file = UploadedFile::fake()->createWithContent('contacts_test.csv', $csvContent);

        $resMerge = $this->actingAs($this->user)->postJson('/api/contacts/import', [
            'file' => $file,
            'duplicate_strategy' => 'merge',
        ]);

        $resMerge->assertStatus(200)
            ->assertJson([
                'imported' => 1,
                'merged' => 1,
            ]);

        $creed = Contact::where('email', 'creed@quabity.com')->first();
        $this->assertEquals('Quabity Assuance', $creed->company_name);
        $this->assertContains('guitar', $creed->tags);

        $meredith = Contact::where('email', 'meredith@supplier.com')->first();
        $this->assertNotNull($meredith);
        $this->assertEquals('Meredith', $meredith->first_name);
        $this->assertEquals('Supplier Relations', $meredith->company_name);

        // 2. Test duplicate_strategy = 'keep' on CSV file upload
        $csvKeep = "first_name,last_name,email,phone\n" .
            "Creed,Duplicate,creed@quabity.com,+15557778888\n";

        $fileKeep = UploadedFile::fake()->createWithContent('contacts_keep.csv', $csvKeep);

        $resKeep = $this->actingAs($this->user)->postJson('/api/contacts/import', [
            'file' => $fileKeep,
            'duplicate_strategy' => 'keep',
        ]);

        $resKeep->assertStatus(200)
            ->assertJson([
                'imported' => 1,
                'merged' => 0,
            ]);

        $this->assertEquals(2, Contact::where('email', 'creed@quabity.com')->count());
    }

    /**
     * 10. Test Google Sheets import mapping.
     */
    public function test_google_sheets_import_contacts_with_mapping(): void
    {
        $mockSheetsService = $this->createMock(GoogleSheetsService::class);
        $mockSheetsService->method('getSheetData')
            ->willReturn([
                ['First Name', 'Last Name', 'Work Email', 'Mobile', 'Tags'], // row 0 header
                ['Jan', 'Levinson', 'jan@corporate.com', '+15551112222', 'executive,candles'],
                ['David', 'Wallace', 'david@suckit.com', '+15553331111', 'cfo,investor'],
            ]);

        $this->app->instance(GoogleSheetsService::class, $mockSheetsService);

        $res = $this->actingAs($this->user)->postJson('/api/integrations/google/import', [
            'spreadsheet_id' => 'sheet_123',
            'sheet_name' => 'Sheet1',
            'duplicate_strategy' => 'merge',
            'mapping' => [
                'first_name' => 0,
                'last_name' => 1,
                'email' => 2,
                'phone' => 3,
                'tags' => 4,
            ]
        ]);

        $res->assertStatus(200)
            ->assertJson([
                'imported' => 2,
                'merged' => 0,
            ]);

        $jan = Contact::where('email', 'jan@corporate.com')->first();
        $this->assertNotNull($jan);
        $this->assertEquals('Jan', $jan->first_name);
        $this->assertContains('candles', $jan->tags);

        $david = Contact::where('email', 'david@suckit.com')->first();
        $this->assertNotNull($david);
        $this->assertEquals('David', $david->first_name);
        $this->assertContains('investor', $david->tags);
    }

    /**
     * 11. Test HubSpot Driver push & pull strictly conforming to v3 REST API.
     */
    public function test_hubspot_driver_push_and_pull_conforms_to_official_api(): void
    {
        $integration = CrmIntegration::create([
            'tenant_id' => $this->tenant->id,
            'provider' => 'hubspot',
            'access_token' => 'mock_hs_access_token',
            'refresh_token' => 'mock_hs_refresh_token',
            'expires_at' => Carbon::now()->addHour(),
            'sync_direction' => 'bidirectional',
            'field_mapping' => [
                'first_name' => 'firstname',
                'last_name' => 'lastname',
                'email' => 'email',
                'phone' => 'phone',
            ]
        ]);

        $contact = Contact::create([
            'tenant_id' => $this->tenant->id,
            'first_name' => 'Erin',
            'last_name' => 'Hannon',
            'email' => 'erin@reception.com',
            'phone' => '+15559991234',
        ]);

        // Mock HubSpot HTTP endpoints for both Push (POST) and Pull (GET)
        Http::fake([
            'https://api.hubapi.com/crm/v3/objects/contacts*' => function (\Illuminate\Http\Client\Request $request) {
                if ($request->method() === 'POST') {
                    return Http::response([
                        'id' => 'hs_contact_9999',
                        'properties' => [
                            'firstname' => 'Erin',
                            'lastname' => 'Hannon',
                            'email' => 'erin@reception.com',
                        ]
                    ], 201);
                }

                return Http::response([
                    'results' => [
                        [
                            'id' => 'hs_contact_8888',
                            'properties' => [
                                'firstname' => 'Gabe',
                                'lastname' => 'Lewis',
                                'email' => 'gabe@sabre.com',
                                'phone' => '+15558882222',
                            ]
                        ]
                    ],
                    'paging' => null,
                ], 200);
            },
        ]);

        $driver = app(HubSpotDriver::class);

        // Test Push
        $log = $driver->pushContact($contact, $integration);
        $this->assertEquals('success', $log->status);
        $this->assertEquals('hs_contact_9999', $log->external_id);

        // Verify ContactActivity type is 'crm_sync' and created without error
        $this->assertDatabaseHas('contact_activities', [
            'contact_id' => $contact->id,
            'type' => 'crm_sync',
        ]);

        // Test Pull
        $pullResult = $driver->pullContacts($integration, 'merge');
        $this->assertTrue($pullResult['success']);
        $this->assertEquals(1, $pullResult['imported']);

        $gabe = Contact::where('email', 'gabe@sabre.com')->first();
        $this->assertNotNull($gabe);
        $this->assertEquals('Gabe', $gabe->first_name);
    }

    /**
     * 12. Test Salesforce Driver push & pull strictly conforming to v57.0 REST API.
     */
    public function test_salesforce_driver_push_and_pull_conforms_to_official_api(): void
    {
        $integration = CrmIntegration::create([
            'tenant_id' => $this->tenant->id,
            'provider' => 'salesforce',
            'access_token' => 'mock_sf_token',
            'refresh_token' => 'mock_sf_refresh',
            'expires_at' => Carbon::now()->addHour(),
            'sync_direction' => 'bidirectional',
            'field_mapping' => [
                'first_name' => 'FirstName',
                'last_name' => 'LastName',
                'email' => 'Email',
                'phone' => 'Phone',
            ],
            'metadata' => [
                'instance_url' => 'https://na1.salesforce.com',
            ]
        ]);

        $contact = Contact::create([
            'tenant_id' => $this->tenant->id,
            'first_name' => 'Nellie',
            'last_name' => 'Bertram',
            'email' => 'nellie@specialprojects.com',
            'phone' => '+15557771234',
        ]);

        Http::fake([
            'https://na1.salesforce.com/services/data/v57.0/sobjects/Contact' => Http::response([
                'id' => '003XXXXXXXXXXXXXXX',
                'success' => true,
                'errors' => []
            ], 201),
        ]);

        $driver = app(SalesforceDriver::class);

        // Test Push
        $log = $driver->pushContact($contact, $integration);
        $this->assertEquals('success', $log->status);
        $this->assertEquals('003XXXXXXXXXXXXXXX', $log->external_id);

        $this->assertDatabaseHas('contact_activities', [
            'contact_id' => $contact->id,
            'type' => 'crm_sync',
        ]);

        // Test Pull SOQL
        Http::fake([
            'https://na1.salesforce.com/services/data/v57.0/query*' => Http::response([
                'totalSize' => 1,
                'done' => true,
                'records' => [
                    [
                        'Id' => '003YYYYYYYYYYYYYYY',
                        'FirstName' => 'Robert',
                        'LastName' => 'California',
                        'Email' => 'robert@lizardking.com',
                        'Phone' => '+15550009999',
                    ]
                ],
                'nextRecordsUrl' => null,
            ], 200),
        ]);

        $pullResult = $driver->pullContacts($integration, 'merge');
        $this->assertTrue($pullResult['success']);
        $this->assertEquals(1, $pullResult['imported']);

        $robert = Contact::where('email', 'robert@lizardking.com')->first();
        $this->assertNotNull($robert);
        $this->assertEquals('Robert', $robert->first_name);
    }

    /**
     * 13. Test Zoho Driver push & pull conforming to Zoho CRM v3 API.
     */
    public function test_zoho_driver_push_and_pull_conforms_to_official_api(): void
    {
        $integration = CrmIntegration::create([
            'tenant_id' => $this->tenant->id,
            'provider' => 'zoho',
            'access_token' => 'mock_zoho_token',
            'refresh_token' => 'mock_zoho_refresh',
            'expires_at' => Carbon::now()->addHour(),
            'sync_direction' => 'bidirectional',
            'field_mapping' => [
                'first_name' => 'First_Name',
                'last_name' => 'Last_Name',
                'email' => 'Email',
                'phone' => 'Phone',
            ],
            'metadata' => [
                'api_domain' => 'https://www.zohoapis.com',
                'api_version' => 'v3',
            ]
        ]);

        $contact = Contact::create([
            'tenant_id' => $this->tenant->id,
            'first_name' => 'Clark',
            'last_name' => 'Green',
            'email' => 'clark@junior.com',
            'phone' => '+15551119999',
        ]);

        Http::fake([
            'https://www.zohoapis.com/crm/v3/Contacts' => Http::response([
                'data' => [
                    [
                        'code' => 'SUCCESS',
                        'details' => ['id' => 'zh_4444444444'],
                        'message' => 'record added',
                        'status' => 'success'
                    ]
                ]
            ], 201),
        ]);

        $driver = app(ZohoDriver::class);

        // Test Push
        $log = $driver->pushContact($contact, $integration);
        $this->assertEquals('success', $log->status);
        $this->assertEquals('zh_4444444444', $log->external_id);

        $this->assertDatabaseHas('contact_activities', [
            'contact_id' => $contact->id,
            'type' => 'crm_sync',
        ]);

        // Test Pull
        Http::fake([
            'https://www.zohoapis.com/crm/v3/Contacts*' => Http::response([
                'data' => [
                    [
                        'id' => 'zh_5555555555',
                        'First_Name' => 'Pete',
                        'Last_Name' => 'Miller',
                        'Email' => 'pete@plop.com',
                        'Phone' => '+15552228888',
                    ]
                ],
                'info' => ['more_records' => false],
            ], 200),
        ]);

        $pullResult = $driver->pullContacts($integration, 'merge');
        $this->assertTrue($pullResult['success']);
        $this->assertEquals(1, $pullResult['imported']);

        $pete = Contact::where('email', 'pete@plop.com')->first();
        $this->assertNotNull($pete);
        $this->assertEquals('Pete', $pete->first_name);
    }

    /**
     * 14. Test CrmIntegrationController syncNow returning top-level imported & merged counts.
     */
    public function test_crm_integration_sync_now_returns_top_level_counts(): void
    {
        $integration = CrmIntegration::create([
            'tenant_id' => $this->tenant->id,
            'provider' => 'hubspot',
            'access_token' => 'mock_token',
            'refresh_token' => 'mock_refresh',
            'expires_at' => Carbon::now()->addHour(),
            'sync_direction' => 'pull',
            'field_mapping' => [
                'first_name' => 'firstname',
                'last_name' => 'lastname',
                'email' => 'email',
            ]
        ]);

        Http::fake([
            'https://api.hubapi.com/crm/v3/objects/contacts*' => Http::response([
                'results' => [
                    [
                        'id' => 'hs_sync_1',
                        'properties' => [
                            'firstname' => 'Mose',
                            'lastname' => 'Schrute',
                            'email' => 'mose@schrute-farms.com',
                        ]
                    ]
                ],
                'paging' => null,
            ], 200),
        ]);

        $res = $this->actingAs($this->user)->postJson('/api/integrations/crm/sync/hubspot', [
            'duplicate_strategy' => 'merge',
        ]);

        $res->assertStatus(200)
            ->assertJson([
                'success' => true,
                'imported' => 1,
                'merged' => 0,
            ])
            ->assertJsonStructure([
                'success',
                'pulled' => ['imported', 'merged'],
                'pushed',
                'imported',
                'merged',
            ]);
    }
}
