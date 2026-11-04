<?php

namespace Tests\Feature;

use App\Models\Tenant;
use App\Models\User;
use App\Models\Contact;
use App\Models\StaffMember;
use App\Models\Appointment;
use App\Models\BookingLink;
use App\Models\TenantGoogleToken;
use App\Models\Flow;
use App\Models\FlowVersion;
use App\Models\FlowExecution;
use App\Services\GoogleCalendarService;
use App\Services\Flow\FlowRunner;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery\MockInterface;
use Tests\TestCase;

class StaffDeepAuditTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenantA;
    protected User $userA;
    protected Tenant $tenantB;
    protected User $userB;

    protected function setUp(): void
    {
        parent::setUp();

        // Tenant A
        $this->tenantA = Tenant::create(['company_name' => 'Acme Healthcare Corp']);
        $this->userA = User::create([
            'tenant_id' => $this->tenantA->id,
            'first_name' => 'Alice',
            'last_name' => 'Admin',
            'email' => 'alice@acmehealthcare.com',
            'password' => bcrypt('password123'),
        ]);

        // Tenant B (for multi-tenant isolation verification)
        $this->tenantB = Tenant::create(['company_name' => 'Globex Innovations']);
        $this->userB = User::create([
            'tenant_id' => $this->tenantB->id,
            'first_name' => 'Bob',
            'last_name' => 'Admin',
            'email' => 'bob@globex.com',
            'password' => bcrypt('password123'),
        ]);
    }

    /**
     * 1. Test Staff creation with full fields, schedule JSON, and color presets.
     */
    public function test_tenant_can_create_staff_member_with_full_fields(): void
    {
        $schedule = [
            'monday' => [['start' => '08:00', 'end' => '16:00']],
            'tuesday' => [['start' => '08:00', 'end' => '16:00']],
            'wednesday' => [['start' => '08:00', 'end' => '16:00']],
            'thursday' => [['start' => '08:00', 'end' => '16:00']],
            'friday' => [['start' => '08:00', 'end' => '14:00']],
            'saturday' => [],
            'sunday' => []
        ];

        $payload = [
            'name' => 'Dr. Gregory House',
            'email' => 'house@princetonplainsboro.org',
            'phone' => '+16095550199',
            'title' => 'Head of Diagnostic Medicine',
            'type' => 'staff',
            'color' => '#3B82F6',
            'avatar_url' => 'https://example.com/avatars/house.jpg',
            'working_hours' => $schedule,
            'google_calendar_id' => 'house.diagnostics@gmail.com',
            'google_sync_enabled' => true,
            'is_active' => true,
        ];

        $res = $this->actingAs($this->userA)->postJson('/api/staff', $payload);

        $res->assertStatus(201)
            ->assertJson([
                'message' => 'Staff member created successfully',
                'staff' => [
                    'name' => 'Dr. Gregory House',
                    'email' => 'house@princetonplainsboro.org',
                    'title' => 'Head of Diagnostic Medicine',
                    'google_sync_enabled' => true,
                    'google_calendar_id' => 'house.diagnostics@gmail.com',
                    'is_active' => true,
                ]
            ]);

        $this->assertDatabaseHas('staff_members', [
            'tenant_id' => $this->tenantA->id,
            'name' => 'Dr. Gregory House',
            'email' => 'house@princetonplainsboro.org',
            'google_calendar_id' => 'house.diagnostics@gmail.com',
            'google_sync_enabled' => 1,
            'is_active' => 1,
        ]);
    }

    /**
     * 2. Test Multi-Tenant Security Isolation: cannot assign user_id from another tenant.
     */
    public function test_cannot_assign_user_from_different_tenant(): void
    {
        // Try creating staff in Tenant A with user_id belonging to Tenant B
        $payload = [
            'name' => 'Infiltrator',
            'email' => 'infiltrator@example.com',
            'user_id' => $this->userB->id, // Tenant B's user!
        ];

        $res = $this->actingAs($this->userA)->postJson('/api/staff', $payload);

        $res->assertStatus(422)
            ->assertJsonValidationErrors(['user_id']);

        // Now test with valid user belonging to Tenant A
        $payload['user_id'] = $this->userA->id;
        $resValid = $this->actingAs($this->userA)->postJson('/api/staff', $payload);
        $resValid->assertStatus(201);
    }

    /**
     * 3. Test Multi-Tenant Isolation: Tenant A cannot access, update, toggle or delete Tenant B's staff.
     */
    public function test_tenant_cannot_access_or_modify_other_tenant_staff(): void
    {
        $staffB = StaffMember::create([
            'tenant_id' => $this->tenantB->id,
            'name' => 'Globex Specialist',
            'email' => 'specialist@globex.com',
            'is_active' => true,
        ]);

        // Tenant A tries to GET staff B
        $this->actingAs($this->userA)->getJson("/api/staff/{$staffB->id}")
            ->assertStatus(404);

        // Tenant A tries to PUT staff B
        $this->actingAs($this->userA)->putJson("/api/staff/{$staffB->id}", ['name' => 'Hacked'])
            ->assertStatus(404);

        // Tenant A tries to toggle status of staff B
        $this->actingAs($this->userA)->postJson("/api/staff/{$staffB->id}/toggle-status")
            ->assertStatus(404);

        // Tenant A tries to DELETE staff B
        $this->actingAs($this->userA)->deleteJson("/api/staff/{$staffB->id}")
            ->assertStatus(404);

        // Verify staff B was untouched
        $this->assertEquals('Globex Specialist', $staffB->fresh()->name);
    }

    /**
     * 4. Test staff directory listing, search, status filtering, and stats accuracy.
     */
    public function test_staff_directory_listing_filtering_and_stats(): void
    {
        $staff1 = StaffMember::create([
            'tenant_id' => $this->tenantA->id,
            'name' => 'Dr. Allison Cameron',
            'email' => 'cameron@acme.com',
            'title' => 'Immunologist',
            'is_active' => true,
        ]);

        $staff2 = StaffMember::create([
            'tenant_id' => $this->tenantA->id,
            'name' => 'Dr. Robert Chase',
            'email' => 'chase@acme.com',
            'title' => 'Intensivist',
            'is_active' => false,
        ]);

        $contact = Contact::create([
            'tenant_id' => $this->tenantA->id,
            'first_name' => 'John',
            'last_name' => 'Doe',
            'email' => 'john.doe@example.com',
        ]);

        // Scheduled appointment
        Appointment::create([
            'tenant_id' => $this->tenantA->id,
            'contact_id' => $contact->id,
            'staff_id' => $staff1->id,
            'start_time' => Carbon::tomorrow()->setHour(10),
            'end_time' => Carbon::tomorrow()->setHour(10)->addMinutes(30),
            'status' => 'scheduled',
        ]);

        // Confirmed appointment (should also be included in booked_appointments stats)
        Appointment::create([
            'tenant_id' => $this->tenantA->id,
            'contact_id' => $contact->id,
            'staff_id' => $staff1->id,
            'start_time' => Carbon::tomorrow()->setHour(14),
            'end_time' => Carbon::tomorrow()->setHour(14)->addMinutes(30),
            'status' => 'confirmed',
        ]);

        // Cancelled appointment (should NOT count in booked_appointments)
        Appointment::create([
            'tenant_id' => $this->tenantA->id,
            'contact_id' => $contact->id,
            'staff_id' => $staff1->id,
            'start_time' => Carbon::tomorrow()->setHour(16),
            'end_time' => Carbon::tomorrow()->setHour(16)->addMinutes(30),
            'status' => 'cancelled',
        ]);

        // 1. List all
        $resAll = $this->actingAs($this->userA)->getJson('/api/staff');
        $resAll->assertStatus(200);
        $this->assertCount(2, $resAll->json('staff'));
        $this->assertEquals(2, $resAll->json('stats.total_staff'));
        $this->assertEquals(1, $resAll->json('stats.active_count'));
        $this->assertEquals(2, $resAll->json('stats.booked_appointments')); // 1 scheduled + 1 confirmed

        // 2. Filter active only
        $resActive = $this->actingAs($this->userA)->getJson('/api/staff?is_active=1');
        $resActive->assertStatus(200);
        $this->assertCount(1, $resActive->json('staff'));
        $this->assertEquals('Dr. Allison Cameron', $resActive->json('staff.0.name'));

        // 3. Search by title
        $resSearch = $this->actingAs($this->userA)->getJson('/api/staff?search=Intensivist');
        $resSearch->assertStatus(200);
        $this->assertCount(1, $resSearch->json('staff'));
        $this->assertEquals('Dr. Robert Chase', $resSearch->json('staff.0.name'));
    }

    /**
     * 5. Test staff update details and working hours schedule.
     */
    public function test_tenant_can_update_staff_details_and_schedule(): void
    {
        $staff = StaffMember::create([
            'tenant_id' => $this->tenantA->id,
            'name' => 'Dr. Eric Foreman',
            'email' => 'foreman@acme.com',
            'title' => 'Neurologist',
            'is_active' => true,
        ]);

        $newSchedule = [
            'monday' => [['start' => '10:00', 'end' => '18:00']],
            'tuesday' => [['start' => '10:00', 'end' => '18:00']],
        ];

        $res = $this->actingAs($this->userA)->putJson("/api/staff/{$staff->id}", [
            'title' => 'Chief of Medicine',
            'color' => '#8B5CF6',
            'working_hours' => $newSchedule,
            'google_calendar_id' => 'foreman.cal@gmail.com',
            'google_sync_enabled' => true,
        ]);

        $res->assertStatus(200)
            ->assertJson([
                'message' => 'Staff member updated successfully',
                'staff' => [
                    'id' => $staff->id,
                    'title' => 'Chief of Medicine',
                    'color' => '#8B5CF6',
                    'google_calendar_id' => 'foreman.cal@gmail.com',
                    'google_sync_enabled' => true,
                ]
            ]);

        $fresh = $staff->fresh();
        $this->assertEquals('Chief of Medicine', $fresh->title);
        $this->assertEquals('#8B5CF6', $fresh->color);
        $this->assertEquals('foreman.cal@gmail.com', $fresh->google_calendar_id);
        $this->assertTrue($fresh->google_sync_enabled);
    }

    /**
     * 6. Test toggling staff active status.
     */
    public function test_tenant_can_toggle_staff_active_status(): void
    {
        $staff = StaffMember::create([
            'tenant_id' => $this->tenantA->id,
            'name' => 'Dr. James Wilson',
            'email' => 'wilson@acme.com',
            'is_active' => true,
        ]);

        // Toggle to inactive
        $res1 = $this->actingAs($this->userA)->postJson("/api/staff/{$staff->id}/toggle-status");
        $res1->assertStatus(200)
            ->assertJson([
                'message' => 'Staff status updated successfully',
                'is_active' => false,
            ]);
        $this->assertFalse($staff->fresh()->is_active);

        // Toggle back to active
        $res2 = $this->actingAs($this->userA)->postJson("/api/staff/{$staff->id}/toggle-status");
        $res2->assertStatus(200)
            ->assertJson([
                'message' => 'Staff status updated successfully',
                'is_active' => true,
            ]);
        $this->assertTrue($staff->fresh()->is_active);
    }

    /**
     * 7. Test Staff member deletion cleanly nullifies appointments and booking links without cascading delete.
     */
    public function test_deleting_staff_nullifies_foreign_keys_in_appointments_and_links(): void
    {
        $staff = StaffMember::create([
            'tenant_id' => $this->tenantA->id,
            'name' => 'Dr. Lawrence Kutner',
            'email' => 'kutner@acme.com',
            'is_active' => true,
        ]);

        $contact = Contact::create([
            'tenant_id' => $this->tenantA->id,
            'first_name' => 'Patient',
            'last_name' => 'One',
            'email' => 'patient@acme.com',
        ]);

        $appointment = Appointment::create([
            'tenant_id' => $this->tenantA->id,
            'contact_id' => $contact->id,
            'staff_id' => $staff->id,
            'start_time' => Carbon::now()->addDay(),
            'end_time' => Carbon::now()->addDay()->addMinutes(30),
            'status' => 'scheduled',
        ]);

        $bookingLink = BookingLink::create([
            'tenant_id' => $this->tenantA->id,
            'name' => 'Kutner Consultation',
            'slug' => 'kutner-consult',
            'duration' => 30,
            'staff_id' => $staff->id,
        ]);

        // Delete staff member
        $res = $this->actingAs($this->userA)->deleteJson("/api/staff/{$staff->id}");
        $res->assertStatus(200)
            ->assertJson(['message' => 'Staff member removed successfully']);

        // Staff member must be deleted
        $this->assertDatabaseMissing('staff_members', ['id' => $staff->id]);

        // Appointment and BookingLink must still exist, with staff_id nullified!
        $this->assertDatabaseHas('appointments', [
            'id' => $appointment->id,
            'staff_id' => null,
        ]);

        $this->assertDatabaseHas('booking_links', [
            'id' => $bookingLink->id,
            'staff_id' => null,
        ]);
    }

    /**
     * 8. Test Google Calendar Verification Endpoint (`POST /api/staff/verify-google-calendar`).
     */
    /**
     * 8a. Test Google Calendar Verification Endpoint: returns error when no Google token connected.
     */
    public function test_verify_google_calendar_endpoint_returns_error_when_no_token(): void
    {
        $resNoToken = $this->actingAs($this->userA)->postJson('/api/staff/verify-google-calendar', [
            'google_calendar_id' => 'dr.house@gmail.com'
        ]);
        $resNoToken->assertStatus(422)
            ->assertJson([
                'success' => false,
            ]);
        $this->assertStringContainsString('No Google Calendar account is connected', $resNoToken->json('message'));
    }

    /**
     * 8b. Test Google Calendar Verification Endpoint: success with mock service.
     */
    public function test_verify_google_calendar_endpoint_success_with_valid_access(): void
    {
        $this->mock(GoogleCalendarService::class, function (MockInterface $mock) {
            $mock->shouldReceive('verifyCalendarAccess')
                ->with($this->tenantA->id, 'primary')
                ->once()
                ->andReturn([
                    'success' => true,
                    'message' => 'Successfully connected to Google Calendar: Hospital Primary',
                    'summary' => 'Hospital Primary',
                    'timeZone' => 'America/New_York',
                ]);
        });

        $resSuccess = $this->actingAs($this->userA)->postJson('/api/staff/verify-google-calendar', [
            'google_calendar_id' => 'primary'
        ]);
        $resSuccess->assertStatus(200)
            ->assertJson([
                'success' => true,
                'summary' => 'Hospital Primary',
                'timeZone' => 'America/New_York',
            ]);
    }

    /**
     * 9. Test staff-specific Google Calendar test sync (`POST /api/staff/{id}/test-google-sync`).
     */
    public function test_test_google_calendar_sync_for_specific_staff(): void
    {
        $staff = StaffMember::create([
            'tenant_id' => $this->tenantA->id,
            'name' => 'Dr. Remy Hadley',
            'email' => 'thirteen@acme.com',
            'google_calendar_id' => 'thirteen.hospital@gmail.com',
            'google_sync_enabled' => true,
            'is_active' => true,
        ]);

        $this->mock(GoogleCalendarService::class, function (MockInterface $mock) use ($staff) {
            $mock->shouldReceive('verifyCalendarAccess')
                ->with($this->tenantA->id, 'thirteen.hospital@gmail.com')
                ->once()
                ->andReturn([
                    'success' => true,
                    'message' => 'Successfully connected to Google Calendar: Dr. Hadley Private',
                    'summary' => 'Dr. Hadley Private',
                    'timeZone' => 'UTC',
                ]);
        });

        $res = $this->actingAs($this->userA)->postJson("/api/staff/{$staff->id}/test-google-sync");
        $res->assertStatus(200)
            ->assertJson([
                'success' => true,
                'summary' => 'Dr. Hadley Private',
            ]);
    }

    /**
     * 10. Test GoogleCalendarService::getTargetCalendarId routes to staff calendar vs primary.
     */
    public function test_google_calendar_target_id_resolution(): void
    {
        $service = app(GoogleCalendarService::class);

        $contact = Contact::create([
            'tenant_id' => $this->tenantA->id,
            'first_name' => 'Patient',
            'last_name' => 'Zero',
        ]);

        // Staff with sync enabled and custom calendar ID
        $staffWithSync = StaffMember::create([
            'tenant_id' => $this->tenantA->id,
            'name' => 'Dr. Chris Taub',
            'google_calendar_id' => 'taub.plastic@gmail.com',
            'google_sync_enabled' => true,
        ]);

        $app1 = Appointment::create([
            'tenant_id' => $this->tenantA->id,
            'contact_id' => $contact->id,
            'staff_id' => $staffWithSync->id,
            'start_time' => Carbon::now()->addDay(),
            'end_time' => Carbon::now()->addDay()->addMinutes(30),
            'status' => 'scheduled',
        ]);

        $this->assertEquals('taub.plastic@gmail.com', $service->getTargetCalendarId($app1));

        // Staff with sync DISABLED -> falls back to 'primary'
        $staffWithoutSync = StaffMember::create([
            'tenant_id' => $this->tenantA->id,
            'name' => 'Dr. Martha Masters',
            'google_calendar_id' => 'masters@gmail.com',
            'google_sync_enabled' => false,
        ]);

        $app2 = Appointment::create([
            'tenant_id' => $this->tenantA->id,
            'contact_id' => $contact->id,
            'staff_id' => $staffWithoutSync->id,
            'start_time' => Carbon::now()->addDay(),
            'end_time' => Carbon::now()->addDay()->addMinutes(30),
            'status' => 'scheduled',
        ]);

        $this->assertEquals('primary', $service->getTargetCalendarId($app2));
    }

    /**
     * 11. Test Appointment Manual Booking: per-staff conflict detection and concurrency.
     */
    public function test_per_staff_conflict_detection_prevents_double_booking(): void
    {
        $contact = Contact::create([
            'tenant_id' => $this->tenantA->id,
            'first_name' => 'Test',
            'last_name' => 'Patient',
            'email' => 'patient@test.com',
        ]);

        $doctorA = StaffMember::create([
            'tenant_id' => $this->tenantA->id,
            'name' => 'Dr. House',
            'is_active' => true,
        ]);

        $doctorB = StaffMember::create([
            'tenant_id' => $this->tenantA->id,
            'name' => 'Dr. Wilson',
            'is_active' => true,
        ]);

        $startTime = Carbon::tomorrow()->setHour(11)->setMinute(0);

        // Book Dr. House at 11:00
        $res1 = $this->actingAs($this->userA)->postJson('/api/appointments', [
            'contact_id' => $contact->id,
            'staff_id' => $doctorA->id,
            'start_time' => $startTime->toIso8601String(),
        ]);
        $res1->assertStatus(201);

        // Try booking Dr. House AGAIN at the same 11:00 time -> MUST FAIL with 422 Conflict
        $resConflict = $this->actingAs($this->userA)->postJson('/api/appointments', [
            'contact_id' => $contact->id,
            'staff_id' => $doctorA->id,
            'start_time' => $startTime->toIso8601String(),
        ]);
        $resConflict->assertStatus(422)
            ->assertJson([
                'message' => 'Time slot conflicts with an existing appointment for this staff member / resource.'
            ]);

        // Dr. Wilson CAN be booked at the exact same 11:00 time because it's a different staff member!
        $resDoctorB = $this->actingAs($this->userA)->postJson('/api/appointments', [
            'contact_id' => $contact->id,
            'staff_id' => $doctorB->id,
            'start_time' => $startTime->toIso8601String(),
        ]);
        $resDoctorB->assertStatus(201);
    }

    /**
     * 12. Test Automation Flow: book_appointment node with explicit staff_id.
     */
    public function test_flow_book_appointment_node_with_explicit_staff_id(): void
    {
        $contact = Contact::create([
            'tenant_id' => $this->tenantA->id,
            'first_name' => 'Sarah',
            'last_name' => 'Connor',
            'email' => 'sarah@skynet.com',
        ]);

        $staff = StaffMember::create([
            'tenant_id' => $this->tenantA->id,
            'name' => 'Dr. Peter Silberman',
            'email' => 'silberman@hospital.com',
            'title' => 'Chief Psychiatrist',
            'is_active' => true,
        ]);

        $flow = Flow::create([
            'tenant_id' => $this->tenantA->id,
            'name' => 'Staff Booking Flow',
            'trigger_type' => 'inbound_message',
            'status' => 'active',
            'created_by' => $this->userA->id,
        ]);

        $definition = [
            'nodes' => [
                [
                    'id' => 'start_trigger',
                    'type' => 'inbound_message',
                    'data' => ['title' => 'Trigger']
                ],
                [
                    'id' => 'book_node',
                    'type' => 'book_appointment',
                    'data' => [
                        'title' => 'Book Appointment Node',
                        'staff_id' => $staff->id,
                        'duration' => 45,
                    ]
                ]
            ],
            'edges' => [
                ['source' => 'start_trigger', 'sourceHandle' => 'out', 'target' => 'book_node', 'targetHandle' => 'in']
            ]
        ];

        $flowVersion = FlowVersion::create([
            'flow_id' => $flow->id,
            'version_number' => 1,
            'definition' => $definition,
            'created_by' => $this->userA->id,
            'status' => 'published',
        ]);

        $futureDate = Carbon::now()->addDays(2)->format('Y-m-d');
        $futureTime = '14:30';

        $execution = FlowExecution::create([
            'flow_id' => $flow->id,
            'flow_version_id' => $flowVersion->id,
            'tenant_id' => $this->tenantA->id,
            'contact_id' => $contact->id,
            'current_node_id' => 'book_node',
            'status' => 'running',
            'context' => [
                'variables' => [
                    'appointment_date' => $futureDate,
                    'appointment_time_input' => $futureTime,
                ]
            ]
        ]);

        $runner = app(FlowRunner::class);
        $runner->execute($execution);

        $execution->refresh();
        $this->assertEquals('completed', $execution->status);

        // Verify appointment was created in DB with correct staff
        $appointment = Appointment::where('tenant_id', $this->tenantA->id)
            ->where('contact_id', $contact->id)
            ->where('staff_id', $staff->id)
            ->first();

        $this->assertNotNull($appointment);
        $this->assertEquals('scheduled', $appointment->status);

        // Verify flow execution context variables
        $this->assertEquals('Dr. Peter Silberman', $execution->context['variables']['appointment_staff_name']);
        $this->assertEquals($staff->id, $execution->context['variables']['appointment_staff_id']);
        $this->assertEquals('silberman@hospital.com', $execution->context['variables']['appointment_staff_email']);
        $this->assertEquals('Chief Psychiatrist', $execution->context['variables']['appointment_staff_title']);
        $this->assertNotEmpty($execution->context['variables']['meeting_link']);
    }

    /**
     * 13. Test Automation Flow: book_appointment node with dynamic chat variable resolution (e.g. 'doctor' or 'selected_staff').
     */
    public function test_flow_book_appointment_dynamic_staff_lookup(): void
    {
        $contact = Contact::create([
            'tenant_id' => $this->tenantA->id,
            'first_name' => 'Miles',
            'last_name' => 'Dyson',
            'email' => 'miles@cyberdyne.com',
        ]);

        $staff = StaffMember::create([
            'tenant_id' => $this->tenantA->id,
            'name' => 'Dr. Beverly Crusher',
            'email' => 'crusher@enterprise.org',
            'title' => 'Chief Medical Officer',
            'is_active' => true,
        ]);

        $flow = Flow::create([
            'tenant_id' => $this->tenantA->id,
            'name' => 'Dynamic Staff Flow',
            'trigger_type' => 'inbound_message',
            'status' => 'active',
            'created_by' => $this->userA->id,
        ]);

        $definition = [
            'nodes' => [
                [
                    'id' => 'book_node',
                    'type' => 'book_appointment',
                    'data' => [
                        'title' => 'Book Dynamic',
                        // Note: NO static staff_id configured here!
                    ]
                ]
            ],
            'edges' => []
        ];

        $flowVersion = FlowVersion::create([
            'flow_id' => $flow->id,
            'version_number' => 1,
            'definition' => $definition,
            'created_by' => $this->userA->id,
            'status' => 'published',
        ]);

        // Context variable simulates chat user replying: "I want to see Dr. Crusher"
        $execution = FlowExecution::create([
            'flow_id' => $flow->id,
            'flow_version_id' => $flowVersion->id,
            'tenant_id' => $this->tenantA->id,
            'contact_id' => $contact->id,
            'current_node_id' => 'book_node',
            'status' => 'running',
            'context' => [
                'variables' => [
                    'selected_staff' => 'Crusher',
                    'appointment_date' => Carbon::now()->addDays(3)->format('Y-m-d'),
                    'appointment_time_input' => '10:00',
                ]
            ]
        ]);

        $runner = app(FlowRunner::class);
        $runner->execute($execution);

        $execution->refresh();
        $this->assertEquals('completed', $execution->status);

        // Verify resolved staff in appointment and context
        $this->assertEquals($staff->id, $execution->context['variables']['appointment_staff_id']);
        $this->assertEquals('Dr. Beverly Crusher', $execution->context['variables']['appointment_staff_name']);
        $this->assertEquals('crusher@enterprise.org', $execution->context['variables']['appointment_staff_email']);
    }

    /**
     * 14. Test Automation Flow: schedule conflict routes to unavailable port.
     */
    public function test_flow_book_appointment_conflict_routes_to_unavailable_port(): void
    {
        $contact = Contact::create([
            'tenant_id' => $this->tenantA->id,
            'first_name' => 'Kyle',
            'last_name' => 'Reese',
            'email' => 'reese@resistance.org',
        ]);

        $staff = StaffMember::create([
            'tenant_id' => $this->tenantA->id,
            'name' => 'Dr. Leonard McCoy',
            'email' => 'mccoy@enterprise.org',
            'is_active' => true,
        ]);

        $bookedSlotStart = Carbon::now()->addDays(4)->setTime(15, 0, 0);
        $bookedSlotEnd = (clone $bookedSlotStart)->addMinutes(30);

        // Pre-existing confirmed appointment for Dr. McCoy
        Appointment::create([
            'tenant_id' => $this->tenantA->id,
            'contact_id' => $contact->id,
            'staff_id' => $staff->id,
            'start_time' => $bookedSlotStart,
            'end_time' => $bookedSlotEnd,
            'status' => 'confirmed',
        ]);

        $flow = Flow::create([
            'tenant_id' => $this->tenantA->id,
            'name' => 'Conflict Detection Flow',
            'trigger_type' => 'inbound_message',
            'status' => 'active',
            'created_by' => $this->userA->id,
        ]);

        $definition = [
            'nodes' => [
                [
                    'id' => 'book_node',
                    'type' => 'book_appointment',
                    'data' => [
                        'staff_id' => $staff->id,
                        'duration' => 30,
                    ]
                ],
                [
                    'id' => 'unavailable_node',
                    'type' => 'send_message',
                    'data' => ['message' => 'Slot is unavailable, please pick another time.']
                ]
            ],
            'edges' => [
                ['source' => 'book_node', 'sourceHandle' => 'unavailable', 'target' => 'unavailable_node', 'targetHandle' => 'in']
            ]
        ];

        $flowVersion = FlowVersion::create([
            'flow_id' => $flow->id,
            'version_number' => 1,
            'definition' => $definition,
            'created_by' => $this->userA->id,
            'status' => 'published',
        ]);

        $execution = FlowExecution::create([
            'flow_id' => $flow->id,
            'flow_version_id' => $flowVersion->id,
            'tenant_id' => $this->tenantA->id,
            'contact_id' => $contact->id,
            'current_node_id' => 'book_node',
            'status' => 'running',
            'context' => [
                'variables' => [
                    'appointment_date' => $bookedSlotStart->format('Y-m-d'),
                    'appointment_time_input' => '15:00',
                ]
            ]
        ]);

        $runner = app(FlowRunner::class);
        $runner->execute($execution);

        $execution->refresh();

        // Node result routed along 'unavailable' handle and moved to 'unavailable_node'
        $this->assertEquals('unavailable_node', $execution->current_node_id);

        // Make sure no new appointment was created during conflict
        $this->assertEquals(1, Appointment::where('tenant_id', $this->tenantA->id)->where('staff_id', $staff->id)->count());
    }
}
