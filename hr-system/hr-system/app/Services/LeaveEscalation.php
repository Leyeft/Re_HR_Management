<?php

namespace App\Services;

use App\Models\LeaveRequest;
use App\Models\User;
use App\Notifications\LeaveUpdate;
use Illuminate\Support\Facades\Notification;

/**
 * Passes to HR whatever a Head hasn't answered by the last working day before the leave
 * starts: new requests still "Awaiting Head", and cancellations of approved leave still
 * waiting for the Head. HR is notified and can decide it; the Head gets an "overdue" warning
 * and can still decide it too (whoever acts first wins). Each request is escalated once.
 *
 * Run once a day by the EscalateOverdueLeave middleware (the first request of the day), or
 * by hand / a scheduler with `php artisan leave:escalate`.
 */
class LeaveEscalation
{
    // Returns how many requests were escalated.
    public function run(): int
    {
        // The deadline is at most a couple of weeks before the start (weekends, holidays),
        // so only look at leave starting soon.
        $candidates = LeaveRequest::with('employee.user')
            ->whereNull('escalated_at')
            ->where(fn ($q) => $q->where('status', 'pending_head')->orWhere(fn ($c) => $c->cancelPending()))
            ->where('start_date', '<=', today()->addDays(14))
            ->get()
            ->filter(fn (LeaveRequest $leave) => $leave->isOverdueForHead());

        foreach ($candidates as $leave) {
            $leave->update(['escalated_at' => now()]); // also written to the activity log

            $hr = User::whereIn('role', ['hr', 'admin'])->get();
            $heads = User::whereHas('employee', fn ($q) => $q->where('department_id', $leave->department_id)->where('rank', 'head'))->get();

            Notification::send($hr, new LeaveUpdate($leave, 'escalated'));
            Notification::send($heads, new LeaveUpdate($leave, 'overdue_head'));
        }

        return $candidates->count();
    }
}
