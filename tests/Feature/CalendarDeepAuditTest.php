<?php

namespace Tests\Feature;

use App\Models\Tenant;
use App\Models\User;
use App\Models\Contact;
use App\Models\ContactActivity;
use App\Models\StaffMember;
use App\Models\BookingLink;
use App\Models\Appointment;
use App\Models\TenantMeetingToken;
use App\Models\TenantGoogleToken;
use App\Services\GoogleCalendarService;
use App\Services\MeetingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;
use Carbon\Carbon;
use Mockery\MockInterface;

class CalendarDeepAuditTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenantA;
    protected User $userA;
    protected StaffMember $staffA1;
    protected StaffMember $staffA2;
    protected Contact $contactA;
    protected BookingLink $bookingLinkA;

    protected Tenant $tenantB;
    protected User $userB;

    protected function setUp(): void
    {
        parent::setUp();
        // Pin test time to a Monday at 08:00 UTC
        Carbon::setTestNow('2026-10-19 08:00:00');

        // Tenant A Setup
        $this->tenantA = Tenant::create([
            'company_name' => 'Alpha Clinic & Wellness',
            'status' => 'active',
        ]);

        $this->userA = User::create([
            'tenant_id' => $this->tenantA->id,
            'first_name' => 'Alice',
            'last_name' => 'Manager',
            'email' => 'alice@alphaclinic.com',
            'password' => bcrypt('password123'),
        ]);

        $this->staffA1 = StaffMember::create([
            'tenant_id' => $this->tenantA->id,
            'name' => 'Dr. Robert Carter',
            'email' => 'robert@alphaclinic.com',
            'title' => 'Lead Cardiologist',
            'type' => 'doctor',
            'color' => '#3B82F6',
            'is_active' => true,
            'working_hours' => [
                'monday' => [['start' => '09:00', 'end' => '12:00']],
                'tuesday' => [['start' => '09:00', 'end' => '12:00']],
            ],
            'google_calendar_id' => 'robert.cal@gmail.com',
            'google_sync_enabled' => true,
        ]);

        $this->staffA2 = StaffMember::create([
            'tenant_id' => $this->tenantA->id,
            'name' => 'Dr. Elena Rostova',
            'email' => 'elena@alphaclinic.com',
            'title' => 'Neurologist',
            'type' => 'doctor',
            'color' => '#10B981',
            'is_active' => true,
            'working_hours' => [
                'monday' => [['start' => '13:00', 'end' => '17:00']],
            ],
        ]);

        $this->contactA = Contact::create([
            'tenant_id' => $this->tenantA->id,
            'first_name' => 'Marcus',
            'last_name' => 'Vance',
            'email' => 'marcus.vance@example.com',
            'phone' => '+14155551234',
        ]);

        $this->bookingLinkA = BookingLink::create([
            'tenant_id' => $this->tenantA->id,
            'name' => 'General Cardiology Consult',
            'slug' => 'cardiology-consult',
            'staff_id' => $this->staffA1->id,
            'duration' => 30,
            'buffer_before' => 0,
            'buffer_after' => 0,
            'location_type' => 'none',
            'working_hours' => [
                'monday' => [['start' => '09:00', 'end' => '17:00']],
                'tuesday' => [['start' => '09:00', 'end' => '17:00']],
            ],
            'is_active' => true,
        ]);

        // Tenant B Setup (for isolation tests)
        $this->tenantB = Tenant::create([
            'company_name' => 'Beta Health Group',
            'status' => 'active',
        ]);

        $this->userB = User::create([
            'tenant_id' => $this->tenantB->id,
            'first_name' => 'Bob',
            'last_name' => 'Admin',
            'email' => 'bob@betahealth.com',
            'password' => bcrypt('password123'),
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @test */
    public function tenant_can_create_appointment_manually_with_validation_and_staff_assignment()
    {
        $this->actingAs($this->userA);

        $payload = [
            'contact_id' => $this->contactA->id,
            'staff_id' => $this->staffA1->id,
            'booking_link_id' => $this->bookingLinkA->id,
            'start_time' => '2026-10-19T09:00:00',
            'notes' => 'Initial medical consultation notes',
        ];

        $response = $this->postJson('/api/appointments', $payload);

        $response->assertStatus(201);
        $appointmentId = $response->json('appointment.id');
        $this->assertNotNull($appointmentId);
        $this->assertEquals('scheduled', $response->json('appointment.status'));
        $this->assertEquals($this->staffA1->id, $response->json('appointment.staff.id'));

        $this->assertDatabaseHas('appointments', [
            'id' => $appointmentId,
            'tenant_id' => $this->tenantA->id,
            'contact_id' => $this->contactA->id,
            'staff_id' => $this->staffA1->id,
            'status' => 'scheduled',
        ]);

        // Verify activity logged
        $this->assertDatabaseHas('contact_activities', [
            'tenant_id' => $this->tenantA->id,
            'contact_id' => $this->contactA->id,
            'type' => 'appointment_scheduled',
        ]);

        // Conflict check: trying to book the exact same slot for the same staff member must fail with 422
        $conflictRes = $this->postJson('/api/appointments', $payload);
        $conflictRes->assertStatus(422)
            ->assertJsonFragment(['message' => 'Time slot conflicts with an existing appointment for this staff member / resource.']);

        // Different staff member at the same time slot must succeed!
        $payloadStaff2 = [
            'contact_id' => $this->contactA->id,
            'staff_id' => $this->staffA2->id,
            'start_time' => '2026-10-19T09:00:00',
            'notes' => 'Concurrent appointment with different doctor',
        ];
        $resStaff2 = $this->postJson('/api/appointments', $payloadStaff2);
        $resStaff2->assertStatus(201);
    }

    /** @test */
    public function tenant_can_reschedule_appointment_with_conflict_detection_and_activity_logging()
    {
        $this->actingAs($this->userA);

        $appointment = Appointment::create([
            'tenant_id' => $this->tenantA->id,
            'contact_id' => $this->contactA->id,
            'staff_id' => $this->staffA1->id,
            'start_time' => Carbon::parse('2026-10-19 10:00:00'),
            'end_time' => Carbon::parse('2026-10-19 10:30:00'),
            'status' => 'scheduled',
        ]);

        // Another appointment at 11:00 for the same staff
        Appointment::create([
            'tenant_id' => $this->tenantA->id,
            'contact_id' => $this->contactA->id,
            'staff_id' => $this->staffA1->id,
            'start_time' => Carbon::parse('2026-10-19 11:00:00'),
            'end_time' => Carbon::parse('2026-10-19 11:30:00'),
            'status' => 'scheduled',
        ]);

        // Attempting to reschedule into the conflicting 11:00 slot must fail (422)
        $conflictRes = $this->putJson("/api/appointments/{$appointment->id}", [
            'start_time' => '2026-10-19T11:00:00',
        ]);
        $conflictRes->assertStatus(422);

        // Rescheduling into a free slot (14:00) must succeed
        $res = $this->putJson("/api/appointments/{$appointment->id}", [
            'start_time' => '2026-10-19T14:00:00',
            'notes' => 'Rescheduled per client request',
        ]);

        $res->assertStatus(200);
        $appointment->refresh();
        $this->assertEquals('2026-10-19 14:00:00', $appointment->start_time->format('Y-m-d H:i:s'));
        $this->assertEquals('Rescheduled per client request', $appointment->notes);

        // Verify activity logged
        $this->assertDatabaseHas('contact_activities', [
            'tenant_id' => $this->tenantA->id,
            'contact_id' => $this->contactA->id,
            'type' => 'appointment_rescheduled',
        ]);
    }

    /** @test */
    public function tenant_can_update_appointment_status_and_cancellation_triggers_cleanup()
    {
        $this->actingAs($this->userA);

        $appointment = Appointment::create([
            'tenant_id' => $this->tenantA->id,
            'contact_id' => $this->contactA->id,
            'staff_id' => $this->staffA1->id,
            'start_time' => Carbon::parse('2026-10-19 10:00:00'),
            'end_time' => Carbon::parse('2026-10-19 10:30:00'),
            'status' => 'scheduled',
            'meeting_link' => 'https://zoom.us/j/999888777',
            'meeting_id' => '999888777',
        ]);

        // 1. Transition to confirmed
        $resConfirmed = $this->putJson("/api/appointments/{$appointment->id}", [
            'status' => 'confirmed',
        ]);
        $resConfirmed->assertStatus(200);
        $appointment->refresh();
        $this->assertEquals('confirmed', $appointment->status);

        // 2. Transition to completed
        $resCompleted = $this->putJson("/api/appointments/{$appointment->id}", [
            'status' => 'completed',
        ]);
        $resCompleted->assertStatus(200);
        $appointment->refresh();
        $this->assertEquals('completed', $appointment->status);

        // 3. Dedicated cancel endpoint
        $resCancelled = $this->putJson("/api/appointments/{$appointment->id}/cancel");
        $resCancelled->assertStatus(200);
        $appointment->refresh();
        $this->assertEquals('cancelled', $appointment->status);

        $this->assertDatabaseHas('contact_activities', [
            'tenant_id' => $this->tenantA->id,
            'contact_id' => $this->contactA->id,
            'type' => 'appointment_cancelled',
        ]);
    }

    /** @test */
    public function tenant_can_hard_delete_appointment_with_full_cleanup()
    {
        $this->actingAs($this->userA);

        $appointment = Appointment::create([
            'tenant_id' => $this->tenantA->id,
            'contact_id' => $this->contactA->id,
            'staff_id' => $this->staffA1->id,
            'start_time' => Carbon::parse('2026-10-19 10:00:00'),
            'end_time' => Carbon::parse('2026-10-19 10:30:00'),
            'status' => 'scheduled',
        ]);

        $res = $this->deleteJson("/api/appointments/{$appointment->id}");
        $res->assertStatus(200)->assertJson(['success' => true]);

        $this->assertDatabaseMissing('appointments', [
            'id' => $appointment->id,
        ]);

        $this->assertDatabaseHas('contact_activities', [
            'tenant_id' => $this->tenantA->id,
            'contact_id' => $this->contactA->id,
            'type' => 'appointment_deleted',
        ]);
    }

    /** @test */
    public function appointment_listing_supports_filtering_by_staff_status_and_date_range()
    {
        $this->actingAs($this->userA);

        Appointment::create([
            'tenant_id' => $this->tenantA->id,
            'contact_id' => $this->contactA->id,
            'staff_id' => $this->staffA1->id,
            'start_time' => Carbon::parse('2026-10-19 09:00:00'),
            'end_time' => Carbon::parse('2026-10-19 09:30:00'),
            'status' => 'scheduled',
        ]);

        Appointment::create([
            'tenant_id' => $this->tenantA->id,
            'contact_id' => $this->contactA->id,
            'staff_id' => $this->staffA2->id,
            'start_time' => Carbon::parse('2026-10-19 14:00:00'),
            'end_time' => Carbon::parse('2026-10-19 14:30:00'),
            'status' => 'confirmed',
        ]);

        Appointment::create([
            'tenant_id' => $this->tenantA->id,
            'contact_id' => $this->contactA->id,
            'staff_id' => $this->staffA1->id,
            'start_time' => Carbon::parse('2026-10-25 10:00:00'),
            'end_time' => Carbon::parse('2026-10-25 10:30:00'),
            'status' => 'completed',
        ]);

        // Filter by staff_id
        $resStaff1 = $this->getJson("/api/appointments?staff_id={$this->staffA1->id}");
        $resStaff1->assertStatus(200);
        $this->assertCount(2, $resStaff1->json('appointments'));

        // Filter by status
        $resStatus = $this->getJson("/api/appointments?status=confirmed");
        $resStatus->assertStatus(200);
        $this->assertCount(1, $resStatus->json('appointments'));
        $this->assertEquals('confirmed', $resStatus->json('appointments.0.status'));

        // Filter by date range
        $resDate = $this->getJson("/api/appointments?start_date=2026-10-19&end_date=2026-10-19");
        $resDate->assertStatus(200);
        $this->assertCount(2, $resDate->json('appointments'));
    }

    /** @test */
    public function zoom_video_meeting_strict_official_api_implementation_and_cleanup()
    {
        TenantMeetingToken::create([
            'tenant_id' => $this->tenantA->id,
            'provider' => 'zoom',
            'access_token' => 'mock_zoom_token',
            'refresh_token' => 'mock_zoom_refresh',
            'expires_at' => Carbon::now()->addHour(),
            'email' => 'zoomhost@alphaclinic.com',
        ]);

        $zoomBookingLink = BookingLink::create([
            'tenant_id' => $this->tenantA->id,
            'name' => 'Zoom Consultation',
            'slug' => 'zoom-telehealth',
            'duration' => 45,
            'location_type' => 'zoom',
            'working_hours' => [
                'monday' => [['start' => '09:00', 'end' => '17:00']],
            ],
            'is_active' => true,
        ]);

        // Mock Zoom API: POST /v2/users/me/meetings and DELETE /v2/meetings/{id}
        Http::fake([
            'https://api.zoom.us/v2/users/me/meetings' => function (\Illuminate\Http\Client\Request $request) {
                $data = $request->data();
                // Validate Zoom Official Schema
                if ($data['type'] !== 2) return Http::response(['message' => 'Type must be scheduled (2)'], 400);
                if ($data['duration'] !== 45) return Http::response(['message' => 'Duration mismatch'], 400);
                if (empty($data['settings']['host_video'])) return Http::response(['message' => 'Missing settings'], 400);

                return Http::response([
                    'id' => 888777666,
                    'join_url' => 'https://zoom.us/j/888777666',
                    'start_time' => $data['start_time'],
                ], 200);
            },
            'https://api.zoom.us/v2/meetings/888777666' => Http::response(null, 204),
        ]);

        $payload = [
            'first_name' => 'Sarah',
            'last_name' => 'Connor',
            'email' => 'sarah@example.com',
            'phone' => '+15551239999',
            'start_time' => '2026-10-19T10:00:00',
        ];

        $res = $this->postJson('/api/public/booking-links/zoom-telehealth/book', $payload);
        $res->assertStatus(200);

        $appointment = Appointment::where('tenant_id', $this->tenantA->id)
            ->where('booking_link_id', $zoomBookingLink->id)
            ->first();

        $this->assertNotNull($appointment);
        $this->assertEquals('https://zoom.us/j/888777666', $appointment->meeting_link);
        $this->assertEquals('888777666', $appointment->meeting_id);

        // Cancel appointment and verify Zoom meeting deletion
        $this->actingAs($this->userA);
        $delRes = $this->putJson("/api/appointments/{$appointment->id}/cancel");
        $delRes->assertStatus(200);

        Http::assertSent(function (\Illuminate\Http\Client\Request $request) {
            return $request->method() === 'DELETE' && $request->url() === 'https://api.zoom.us/v2/meetings/888777666';
        });
    }

    /** @test */
    public function microsoft_teams_video_meeting_strict_official_graph_api_implementation_and_cleanup()
    {
        TenantMeetingToken::create([
            'tenant_id' => $this->tenantA->id,
            'provider' => 'teams',
            'access_token' => 'mock_teams_token',
            'refresh_token' => 'mock_teams_refresh',
            'expires_at' => Carbon::now()->addHour(),
            'email' => 'admin@alphaclinic.com',
        ]);

        $teamsBookingLink = BookingLink::create([
            'tenant_id' => $this->tenantA->id,
            'name' => 'Teams Health Check',
            'slug' => 'teams-health-check',
            'duration' => 30,
            'location_type' => 'teams',
            'working_hours' => [
                'monday' => [['start' => '09:00', 'end' => '17:00']],
            ],
            'is_active' => true,
        ]);

        $graphMeetingId = 'MSo0MTUyYTgtODQxMS00MGUzLThiNzEtM2M0ZGE2OTU0MjAwKgAxKgEk';
        $graphJoinWebUrl = 'https://teams.microsoft.com/l/meetup-join/19%3ameeting_test%40thread.v2/0?context=%7b%22Tid%22%3a%22test%22%7d';

        // Mock Graph API: POST /v1.0/me/onlineMeetings and DELETE /v1.0/me/onlineMeetings/{id}
        Http::fake([
            'https://graph.microsoft.com/v1.0/me/onlineMeetings' => function (\Illuminate\Http\Client\Request $request) use ($graphMeetingId, $graphJoinWebUrl) {
                $data = $request->data();
                // Validate Microsoft Graph onlineMeeting schema
                if (empty($data['startDateTime']) || empty($data['endDateTime'])) {
                    return Http::response(['error' => 'Missing start/end datetime'], 400);
                }
                if (empty($data['subject'])) {
                    return Http::response(['error' => 'Missing subject'], 400);
                }
                if (empty($data['participants']['attendees'][0]['emailAddress']['address'])) {
                    return Http::response(['error' => 'Missing attendee email'], 400);
                }

                return Http::response([
                    'id' => $graphMeetingId,
                    'joinWebUrl' => $graphJoinWebUrl,
                    'subject' => $data['subject'],
                ], 201);
            },
            "https://graph.microsoft.com/v1.0/me/onlineMeetings/{$graphMeetingId}" => Http::response(null, 204),
        ]);

        $payload = [
            'first_name' => 'Jonathan',
            'last_name' => 'Doe',
            'email' => 'jdoe@example.com',
            'phone' => '+15559876543',
            'start_time' => '2026-10-19T11:00:00',
        ];

        $res = $this->postJson('/api/public/booking-links/teams-health-check/book', $payload);
        $res->assertStatus(200);

        $appointment = Appointment::where('tenant_id', $this->tenantA->id)
            ->where('booking_link_id', $teamsBookingLink->id)
            ->first();

        $this->assertNotNull($appointment);
        $this->assertEquals($graphJoinWebUrl, $appointment->meeting_link);
        $this->assertEquals($graphMeetingId, $appointment->meeting_id);

        // Cancel appointment and verify Teams Graph API deletion
        $this->actingAs($this->userA);
        $delRes = $this->putJson("/api/appointments/{$appointment->id}/cancel");
        $delRes->assertStatus(200);

        Http::assertSent(function (\Illuminate\Http\Client\Request $request) use ($graphMeetingId) {
            return $request->method() === 'DELETE' && $request->url() === "https://graph.microsoft.com/v1.0/me/onlineMeetings/{$graphMeetingId}";
        });
    }

    /** @test */
    public function public_booking_slots_respect_staff_specific_working_hours()
    {
        // Link has general hours 09:00 - 17:00, but staffA2 working hours on Monday are strictly 13:00 - 17:00
        $res = $this->getJson("/api/public/booking-links/cardiology-consult?date=2026-10-19&staff_id={$this->staffA2->id}");
        $res->assertStatus(200);

        $slots = $res->json('slots');
        $this->assertNotEmpty($slots);

        // Every slot must be at or after 13:00
        foreach ($slots as $slot) {
            $slotHour = Carbon::parse($slot)->hour;
            $this->assertGreaterThanOrEqual(13, $slotHour, "Slot {$slot} should be at or after 13:00 per staff schedule");
        }
    }

    /** @test */
    public function public_booking_link_skips_past_slots_on_current_day()
    {
        // Currently tested at 08:00 UTC. Let's move time to 10:15 UTC.
        Carbon::setTestNow('2026-10-19 10:15:00');

        $res = $this->getJson("/api/public/booking-links/cardiology-consult?date=2026-10-19&staff_id={$this->staffA1->id}");
        $res->assertStatus(200);

        $slots = $res->json('slots');

        // 09:00, 09:30, 10:00 slots must NOT be present because they are in the past!
        $this->assertNotContains('2026-10-19T09:00:00+00:00', $slots);
        $this->assertNotContains('2026-10-19T09:30:00+00:00', $slots);
        $this->assertNotContains('2026-10-19T10:00:00+00:00', $slots);

        // 10:30 and 11:00 should be available (staffA1 working hours 09:00 - 12:00)
        $this->assertContains('2026-10-19T10:30:00+00:00', $slots);
        $this->assertContains('2026-10-19T11:00:00+00:00', $slots);
    }

    /** @test */
    public function public_booking_strictly_prevents_booking_slots_in_the_past()
    {
        Carbon::setTestNow('2026-10-19 14:00:00');

        $payload = [
            'first_name' => 'Past',
            'last_name' => 'Booker',
            'email' => 'past@example.com',
            'phone' => '+15550001111',
            'start_time' => '2026-10-19T10:00:00', // 4 hours in the past
        ];

        $res = $this->postJson('/api/public/booking-links/cardiology-consult/book', $payload);
        $res->assertStatus(422)
            ->assertJsonFragment(['message' => 'Cannot book an appointment in the past.']);
    }

    /** @test */
    public function multi_tenant_isolation_prevents_cross_tenant_access_and_modification()
    {
        $appointmentA = Appointment::create([
            'tenant_id' => $this->tenantA->id,
            'contact_id' => $this->contactA->id,
            'staff_id' => $this->staffA1->id,
            'start_time' => Carbon::parse('2026-10-19 10:00:00'),
            'end_time' => Carbon::parse('2026-10-19 10:30:00'),
            'status' => 'scheduled',
        ]);

        // User B logs in
        $this->actingAs($this->userB);

        // Tenant B cannot see Tenant A's appointments in list
        $listRes = $this->getJson('/api/appointments');
        $listRes->assertStatus(200);
        $this->assertEmpty($listRes->json('appointments'));

        // Tenant B cannot update Tenant A's appointment (404)
        $updateRes = $this->putJson("/api/appointments/{$appointmentA->id}", [
            'status' => 'confirmed',
        ]);
        $updateRes->assertStatus(404);

        // Tenant B cannot cancel Tenant A's appointment (404)
        $cancelRes = $this->putJson("/api/appointments/{$appointmentA->id}/cancel");
        $cancelRes->assertStatus(404);

        // Tenant B cannot delete Tenant A's appointment (404)
        $deleteRes = $this->deleteJson("/api/appointments/{$appointmentA->id}");
        $deleteRes->assertStatus(404);

        // Appointment is untouched
        $appointmentA->refresh();
        $this->assertEquals('scheduled', $appointmentA->status);
    }
}
