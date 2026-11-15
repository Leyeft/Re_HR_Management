<?php

namespace Tests\Feature\Api;

use App\Models\ActivityLog;
use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Overdue leave: whatever the Head hasn't answered by the last working day before the leave
 * (a new request, or a cancellation) is passed to HR by the daily check, which runs on the
 * first API request of the day. HR is told and may decide; the Head is warned and may still
 * decide. Whoever acts first wins.
 *
 * Dates: the leave starts Monday 7 Dec 2026, so the deadline is Friday 4 Dec.
 */
class LeaveEscalationApiTest extends TestCase
{
    use RefreshDatabase;

    private const START = '2026-12-07';     // Monday
    private const DAY_BEFORE_DEADLINE = '2026-12-03 09:00'; // Thursday
    private const DEADLINE = '2026-12-04 09:00';             // Friday

    private Employee $head;
    private Employee $staff;
    private User $hr;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(self::DAY_BEFORE_DEADLINE);
        $this->head = $this->makeEmployee(['rank' => 'head']);
        $this->staff = $this->makeEmployee();
        $this->hr = User::factory()->create(['role' => 'hr']);
    }

    private function leave(array $attrs = []): LeaveRequest
    {
        return LeaveRequest::create($attrs + [
            'employee_id' => $this->staff->id,
            'department_id' => $this->staff->department_id,
            'type' => 'annual',
            'start_date' => self::START,
            'end_date' => '2026-12-08',
            'reason' => 'Family trip',
            'status' => 'pending_head',
        ]);
    }

    private function approvedLeaveWithCancelRequest(): LeaveRequest
    {
        $leave = $this->leave(['status' => 'approved', 'head_approved_at' => now(), 'hr_approved_at' => now()]);
        Sanctum::actingAs($this->staff->user);
        $this->postJson("/api/leave-requests/{$leave->id}/cancel", ['cancellation_reason' => 'Trip off'])
            ->assertOk()->assertJsonPath('data.cancel_approver', 'head');

        return $leave;
    }

    // Any API request: the first one of the day runs the check.
    private function visit(User $user)
    {
        Sanctum::actingAs($user);

        return $this->getJson('/api/notifications/unread-count');
    }

    private function events(User $user): array
    {
        return $user->notifications()->get()->pluck('data.event')->all();
    }

    public function test_the_deadline_is_the_last_working_day_before_the_leave(): void
    {
        $this->assertSame('2026-12-04', $this->leave()->escalationDeadline()->toDateString()); // Mon → Fri
        $this->assertSame('2026-12-08', $this->leave(['start_date' => '2026-12-09', 'end_date' => '2026-12-09'])->escalationDeadline()->toDateString());
    }

    public function test_a_request_the_head_ignores_goes_to_hr_the_day_before(): void
    {
        $leave = $this->leave();

        // Thursday: not yet.
        $this->visit($this->hr)->assertOk();
        $this->assertNull($leave->fresh()->escalated_at);
        $this->getJson('/api/hr/leave-requests')->assertJsonPath('meta.total', 0);

        // Friday: passed to HR, and the Head is warned.
        $this->travelTo(self::DEADLINE);
        $this->visit($this->staff->user)->assertOk();
        $this->assertNotNull($leave->fresh()->escalated_at);
        $this->assertSame(['escalated'], $this->events($this->hr));
        $this->assertContains('overdue_head', $this->events($this->head->user));
        $this->assertStringContainsString('passed to HR', $this->head->user->notifications()->latest()->first()->data['message']);
        $this->assertTrue(ActivityLog::where('subject_type', 'LeaveRequest')->where('description', 'like', '%escalated at%')->exists());

        // HR sees it (first in the list) and can give the final decision.
        Sanctum::actingAs($this->hr);
        $this->getJson('/api/hr/leave-requests')->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.escalated', true)
            ->assertJsonPath('data.0.status', 'pending_head');
        $this->getJson('/api/hr/leave-requests?status=pending_head')->assertJsonPath('meta.total', 1);
        $this->postJson("/api/hr/leave-requests/{$leave->id}/approve")->assertOk()->assertJsonPath('data.status', 'approved');
        $this->assertContains('approved', $this->events($this->staff->user));

        // Too late for the Head now.
        Sanctum::actingAs($this->head->user);
        $this->postJson("/api/approvals/{$leave->id}/approve")->assertStatus(422)->assertJsonPath('code', 'wrong_stage');
    }

    public function test_the_head_can_still_decide_after_it_was_passed_to_hr(): void
    {
        $leave = $this->leave();
        $this->travelTo(self::DEADLINE);
        $this->visit($this->head->user);

        $this->postJson("/api/approvals/{$leave->id}/approve")->assertOk()->assertJsonPath('data.status', 'pending_hr')
            ->assertJsonPath('data.escalated', false);

        // Back to the normal flow: HR signs off.
        Sanctum::actingAs($this->hr);
        $this->postJson("/api/hr/leave-requests/{$leave->id}/approve")->assertOk();
    }

    public function test_hr_cannot_decide_before_it_is_escalated(): void
    {
        $leave = $this->leave();
        Sanctum::actingAs($this->hr);
        $this->postJson("/api/hr/leave-requests/{$leave->id}/approve")->assertForbidden();
    }

    public function test_an_ignored_cancellation_goes_to_hr_the_day_before(): void
    {
        $leave = $this->approvedLeaveWithCancelRequest();

        // Thursday: still the Head's call.
        Sanctum::actingAs($this->hr);
        $this->postJson("/api/hr/leave-requests/{$leave->id}/cancellation/approve")->assertStatus(422)->assertJsonPath('code', 'wrong_approver');

        $this->travelTo(self::DEADLINE);
        $this->visit($this->hr);
        $this->assertContains('escalated', $this->events($this->hr));
        $this->assertStringContainsString('request to cancel', $this->hr->notifications()->latest()->first()->data['message']);
        $this->assertContains('overdue_head', $this->events($this->head->user));

        $this->getJson('/api/hr/leave-requests')->assertJsonPath('data.0.escalated', true)->assertJsonPath('data.0.cancel_pending', true);
        $this->postJson("/api/hr/leave-requests/{$leave->id}/cancellation/approve")->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->assertContains('cancel_approved', $this->events($this->staff->user));
    }

    public function test_asking_to_cancel_again_starts_a_fresh_wait_for_the_head(): void
    {
        $leave = $this->leave(['status' => 'approved', 'head_approved_at' => now(), 'hr_approved_at' => now(), 'escalated_at' => now()]);

        Sanctum::actingAs($this->staff->user);
        $this->postJson("/api/leave-requests/{$leave->id}/cancel", ['cancellation_reason' => 'Trip off'])
            ->assertOk()->assertJsonPath('data.escalated', false);
        $this->assertNull($leave->fresh()->escalated_at);
    }

    public function test_the_check_runs_once_a_day_and_catches_up_later(): void
    {
        $this->travelTo(self::DEADLINE);
        $this->visit($this->hr); // today's check is done, nothing was waiting

        $leave = $this->leave(); // arrives after the check
        $this->visit($this->hr);
        $this->assertNull($leave->fresh()->escalated_at);

        // Nobody used the app at the weekend; Monday's first request catches it.
        $this->travelTo('2026-12-07 08:00');
        $this->visit($this->staff->user);
        $this->assertNotNull($leave->fresh()->escalated_at);

        // Escalated only once.
        $this->travelTo('2026-12-08 08:00');
        $this->visit($this->hr);
        $this->assertCount(1, $this->events($this->hr));
    }

    public function test_heads_own_leave_and_leave_far_ahead_are_not_escalated(): void
    {
        $this->travelTo(self::DEADLINE);
        $later = $this->leave(['start_date' => '2026-12-14', 'end_date' => '2026-12-14']);
        $ownCancel = $this->leave(['employee_id' => $this->head->id, 'status' => 'approved', 'cancel_requested_at' => now()]); // HR's call anyway

        $this->visit($this->hr);
        $this->assertNull($later->fresh()->escalated_at);
        $this->assertNull($ownCancel->fresh()->escalated_at);
    }

    public function test_it_can_be_switched_off_and_run_by_command(): void
    {
        config(['app.leave_auto_escalate' => false]);
        $leave = $this->leave();
        $this->travelTo(self::DEADLINE);

        $this->visit($this->hr);
        $this->assertNull($leave->fresh()->escalated_at);

        $this->artisan('leave:escalate')->expectsOutputToContain('1 overdue leave request(s) passed to HR.')->assertSuccessful();
        $this->assertNotNull($leave->fresh()->escalated_at);
    }
}
