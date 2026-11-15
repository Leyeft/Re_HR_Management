<?php

namespace Tests\Feature\Api;

use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Cancelling leave: withdrawn at once while nobody has approved it; once someone has,
 * the Head approves the cancellation (HR for a Head's own leave or a department with no
 * Head), and HR is told when a Head approves one. Started leave can't be cancelled,
 * except sick leave.
 */
class LeaveCancellationApiTest extends TestCase
{
    use RefreshDatabase;

    private function leave(Employee $employee, array $attrs = []): LeaveRequest
    {
        $monday = $this->nextWeekday(1, now()->addWeek());

        return LeaveRequest::create($attrs + [
            'employee_id' => $employee->id,
            'department_id' => $employee->department_id,
            'type' => 'annual',
            'start_date' => $monday->toDateString(),
            'end_date' => $monday->copy()->addDays(2)->toDateString(),
            'reason' => 'Trip',
            'status' => 'approved',
            'head_approved_at' => now(),
            'hr_approved_at' => now(),
        ]);
    }

    private function cancel(Employee $employee, LeaveRequest $leave)
    {
        Sanctum::actingAs($employee->user);

        return $this->postJson("/api/leave-requests/{$leave->id}/cancel", ['cancellation_reason' => 'Plans changed']);
    }

    private function lastEvent(User $user): ?string
    {
        return $user->notifications()->latest()->first()?->data['event'];
    }

    public function test_a_request_nobody_approved_yet_is_cancelled_at_once(): void
    {
        $head = $this->makeEmployee(['rank' => 'head']);
        $staff = $this->makeEmployee();
        $hr = User::factory()->create(['role' => 'hr']);
        $leave = $this->leave($staff, ['status' => 'pending_head', 'head_approved_at' => null, 'hr_approved_at' => null]);

        $this->cancel($staff, $leave)->assertOk()
            ->assertJsonPath('data.status', 'cancelled')
            ->assertJsonPath('message', 'Leave request cancelled.');

        $this->assertSame('cancelled', $this->lastEvent($head->user));
        $this->assertNull($this->lastEvent($hr)); // HR never saw it
    }

    public function test_a_heads_own_request_waiting_for_hr_is_cancelled_at_once(): void
    {
        $head = $this->makeEmployee(['rank' => 'head']);
        $hr = User::factory()->create(['role' => 'hr']);
        $leave = $this->leave($head, ['status' => 'pending_hr', 'head_approved_at' => null, 'hr_approved_at' => null]);

        $this->cancel($head, $leave)->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->assertSame('cancelled', $this->lastEvent($hr));
    }

    public function test_cancelling_approved_leave_needs_the_head_and_then_hr_is_told(): void
    {
        $head = $this->makeEmployee(['rank' => 'head']);
        $staff = $this->makeEmployee();
        $hr = User::factory()->create(['role' => 'hr']);
        $leave = $this->leave($staff);

        // Asking doesn't cancel it yet: the days stay booked.
        $this->cancel($staff, $leave)->assertOk()
            ->assertJsonPath('data.status', 'approved')
            ->assertJsonPath('data.cancel_pending', true)
            ->assertJsonPath('data.cancel_approver', 'head')
            ->assertJsonPath('data.can_cancel', false)
            ->assertJsonPath('message', 'Cancellation sent to your Head of Department for approval.');
        $this->getJson('/api/leave-requests/summary')->assertJsonPath('data.annual.taken', 3);
        $this->cancel($staff, $leave)->assertStatus(422)->assertJsonPath('code', 'cancel_pending');

        $this->assertSame('cancel_requested', $this->lastEvent($head->user));
        $this->assertNull($this->lastEvent($hr));

        // HR can't decide it: it's the Head's call.
        Sanctum::actingAs($hr);
        $this->postJson("/api/hr/leave-requests/{$leave->id}/cancellation/approve")->assertStatus(422)->assertJsonPath('code', 'wrong_approver');

        // The Head sees it in Approvals and approves.
        Sanctum::actingAs($head->user);
        $this->getJson('/api/approvals')->assertOk()->assertJsonPath('data.0.id', $leave->id)->assertJsonPath('data.0.cancel_pending', true);
        $this->postJson("/api/approvals/{$leave->id}/cancellation/approve")->assertOk()
            ->assertJsonPath('data.status', 'cancelled')
            ->assertJsonPath('data.cancel_pending', false);
        $this->getJson('/api/approvals')->assertOk()->assertJsonPath('meta.total', 0);

        // The employee gets the days back; HR is told the Head approved it.
        $this->assertSame('cancel_approved', $this->lastEvent($staff->user));
        $this->assertSame('cancelled_by_head', $this->lastEvent($hr));
        $this->assertStringContainsString("Approved by Head {$head->user->name}", $hr->notifications()->first()->data['message']);
        Sanctum::actingAs($staff->user);
        $this->getJson('/api/leave-requests/summary')->assertJsonPath('data.annual.taken', 0);
    }

    public function test_the_head_can_refuse_and_the_leave_stands(): void
    {
        $head = $this->makeEmployee(['rank' => 'head']);
        $staff = $this->makeEmployee();
        $leave = $this->leave($staff);
        $this->cancel($staff, $leave)->assertOk();

        Sanctum::actingAs($head->user);
        $this->postJson("/api/approvals/{$leave->id}/cancellation/reject", [])->assertStatus(422);
        $this->postJson("/api/approvals/{$leave->id}/cancellation/reject", ['rejection_reason' => 'We need you that week'])->assertOk()
            ->assertJsonPath('data.status', 'approved')
            ->assertJsonPath('data.cancel_pending', false)
            ->assertJsonPath('data.cancel_rejection_reason', 'We need you that week');

        $this->assertSame('cancel_rejected', $this->lastEvent($staff->user));

        // The employee may ask again.
        $this->cancel($staff, $leave)->assertOk()->assertJsonPath('data.cancel_pending', true);
    }

    public function test_hr_cannot_sign_off_a_request_while_its_cancellation_is_pending(): void
    {
        $this->makeEmployee(['rank' => 'head']);
        $staff = $this->makeEmployee();
        $leave = $this->leave($staff, ['status' => 'pending_hr', 'hr_approved_at' => null]); // Head approved it

        $this->cancel($staff, $leave)->assertOk()->assertJsonPath('data.cancel_approver', 'head');

        Sanctum::actingAs(User::factory()->create(['role' => 'hr']));
        $this->postJson("/api/hr/leave-requests/{$leave->id}/approve")->assertStatus(422)->assertJsonPath('code', 'cancel_pending');
    }

    public function test_hr_decides_cancelling_a_heads_own_approved_leave(): void
    {
        $head = $this->makeEmployee(['rank' => 'head']);
        $otherHead = $this->makeEmployee(['rank' => 'head']); // same department
        $hr = User::factory()->create(['role' => 'hr']);
        $leave = $this->leave($head, ['head_approved_at' => null]);

        $this->cancel($head, $leave)->assertOk()
            ->assertJsonPath('data.cancel_approver', 'hr')
            ->assertJsonPath('message', 'Cancellation sent to HR for approval.');
        $this->assertSame('cancel_requested', $this->lastEvent($hr));

        // Another Head can't decide it, and it isn't in their Approvals.
        Sanctum::actingAs($otherHead->user);
        $this->getJson('/api/approvals')->assertOk()->assertJsonPath('meta.total', 0);
        $this->postJson("/api/approvals/{$leave->id}/cancellation/approve")->assertStatus(422)->assertJsonPath('code', 'wrong_approver');

        Sanctum::actingAs($hr);
        $this->postJson("/api/hr/leave-requests/{$leave->id}/cancellation/approve")->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->assertSame('cancel_approved', $this->lastEvent($head->user));
    }

    public function test_started_leave_cannot_be_cancelled_but_sick_leave_can(): void
    {
        $head = $this->makeEmployee(['rank' => 'head']);
        $staff = $this->makeEmployee();

        $started = $this->leave($staff, ['start_date' => today()->toDateString(), 'end_date' => today()->addDay()->toDateString()]);
        $this->cancel($staff, $started)->assertStatus(422)->assertJsonPath('code', 'leave_started');
        $this->assertFalse($started->fresh()->canBeCancelled());

        $lastMonday = now()->subWeek()->startOfWeek();
        $sick = $this->leave($staff, ['type' => 'sick', 'start_date' => $lastMonday->toDateString(), 'end_date' => $lastMonday->toDateString(), 'head_approved_at' => null, 'hr_approved_at' => null]);
        $this->cancel($staff, $sick)->assertOk()->assertJsonPath('data.cancel_approver', 'head');

        Sanctum::actingAs($head->user);
        $this->postJson("/api/approvals/{$sick->id}/cancellation/approve")->assertOk()->assertJsonPath('data.status', 'cancelled');
    }

    public function test_only_the_right_people_can_decide(): void
    {
        $head = $this->makeEmployee(['rank' => 'head']);
        $staff = $this->makeEmployee();
        $leave = $this->leave($staff);
        $this->cancel($staff, $leave)->assertOk();

        // A colleague, and a Head of another department.
        Sanctum::actingAs($this->makeEmployee()->user);
        $this->postJson("/api/approvals/{$leave->id}/cancellation/approve")->assertForbidden();

        $elsewhere = \App\Models\Department::create(['name' => 'IT']);
        Sanctum::actingAs($this->makeEmployee(['rank' => 'head', 'department' => $elsewhere])->user);
        $this->postJson("/api/approvals/{$leave->id}/cancellation/approve")->assertForbidden();

        // Nothing waiting → wrong stage.
        Sanctum::actingAs($head->user);
        $this->postJson("/api/approvals/{$leave->id}/cancellation/approve")->assertOk();
        $this->postJson("/api/approvals/{$leave->id}/cancellation/approve")->assertStatus(422)->assertJsonPath('code', 'wrong_stage');
    }
}
