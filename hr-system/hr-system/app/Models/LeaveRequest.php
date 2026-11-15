<?php

namespace App\Models;

use App\Models\Concerns\LogsActivity;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One leave request.
 *
 * - type: 'annual' (counts against the allowance), 'sick' (own 30-day cap, recorded straight
 *   away) or 'professional' (no limit).
 * - status flow:  pending_head → pending_hr → approved
 *                 (rejected at either step, or cancelled by the owner)
 * - head_approved_by / hr_approved_by: who signed off each step, and when.
 * - sent_to_hr_at: when it reached HR (set automatically, see booted()).
 * - Cancelling: a request nobody has approved yet is withdrawn at once. One someone already
 *   approved needs the cancellation approved (cancel_requested_at → cancel_decided_at): by the
 *   Head, or by HR for a Head's own leave / a department with no Head (cancelApprover()).
 * - Overdue: if the Head hasn't answered a request (or a cancellation) by the last working day
 *   before the leave (escalationDeadline()), it is passed to HR (escalated_at, see
 *   App\Services\LeaveEscalation). HR can then decide it too, and the Head is warned.
 * - Visibility: a request waiting for the Head is seen only by the owner and their Head
 *   (until it is escalated).
 *   HR/Admin's All Leave list shows only requests that reached HR (reachedHr()); the
 *   employee's record shows everything except requests still waiting (decidedByHead()).
 * - days(): the number of WORKING days (weekends and public holidays don't count).
 *
 * The rules for creating and deciding requests live in App\Services\LeaveService.
 */
class LeaveRequest extends Model
{
    use HasFactory;
    use LogsActivity;

    // e.g. "#12 (Bobby Lim, 2026-11-23 → 2026-11-25)" in the activity log.
    public function activityLabel(): string
    {
        $who = $this->employee?->user?->name ?? 'unknown';

        return "#{$this->id} ({$who}, {$this->start_date?->format('Y-m-d')} → {$this->end_date?->format('Y-m-d')})";
    }

    protected $fillable = [
        'employee_id',
        'department_id',
        'type',
        'start_date',
        'end_date',
        'reason',
        'status',
        'rejection_reason',
        'cancellation_reason',
        'cancel_requested_at',
        'cancel_decided_by',
        'cancel_decided_at',
        'cancel_rejection_reason',
        'escalated_at',
        'head_approved_by',
        'head_approved_at',
        'sent_to_hr_at',
        'hr_approved_by',
        'hr_approved_at',
    ];

    protected $casts = [
        'start_date' => 'date:Y-m-d',
        'end_date' => 'date:Y-m-d',
        'head_approved_at' => 'datetime',
        'sent_to_hr_at' => 'datetime',
        'hr_approved_at' => 'datetime',
        'cancel_requested_at' => 'datetime',
        'cancel_decided_at' => 'datetime',
        'escalated_at' => 'datetime',
    ];

    // Stamp the moment a request reaches HR: waiting for HR, or approved straight away (sick
    // leave). Done here so every path (service, seeder, tests) records it the same way.
    protected static function booted(): void
    {
        static::saving(function (LeaveRequest $leave) {
            if (! $leave->sent_to_hr_at && in_array($leave->status, ['pending_hr', 'approved'], true)) {
                $leave->sent_to_hr_at = now();
            }
        });
    }

    // HR/Admin's All Leave list and its export: only requests that reached HR, either the normal
    // way or because the Head didn't answer in time (escalated).
    public function scopeReachedHr($query)
    {
        return $query->where(fn ($q) => $q->whereNotNull('sent_to_hr_at')->orWhereNotNull('escalated_at'));
    }

    // An employee's record as HR/Admin see it: everything except requests still waiting for the Head.
    public function scopeDecidedByHead($query)
    {
        return $query->where('status', '!=', 'pending_head');
    }

    /* ===== Cancelling ===== */

    // The employee asked to cancel and nobody has decided yet.
    public function isCancelPending(): bool
    {
        return $this->cancel_requested_at !== null && $this->cancel_decided_at === null;
    }

    public function scopeCancelPending($query)
    {
        return $query->whereNotNull('cancel_requested_at')->whereNull('cancel_decided_at');
    }

    // Nobody has said yes yet (waiting for the Head, or for HR after skipping the Head),
    // so the owner can simply withdraw it.
    public function isUnapproved(): bool
    {
        return $this->status === 'pending_head' || ($this->status === 'pending_hr' && $this->head_approved_at === null);
    }

    // Who approves cancelling this request: its department's Head, or HR when the owner is
    // a Head (they can't approve their own) or the department has no Head.
    public function cancelApprover(): string
    {
        if ($this->employee?->rank === 'head') {
            return 'hr';
        }

        $hasHead = Employee::where('department_id', $this->department_id)->where('rank', 'head')->exists();

        return $hasHead ? 'head' : 'hr';
    }

    // Whether the owner can ask to cancel it now. Leave someone approved can't be cancelled
    // once it has started, except sick leave (always recorded after the fact).
    public function canBeCancelled(): bool
    {
        if (! in_array($this->status, ['pending_head', 'pending_hr', 'approved'], true) || $this->isCancelPending()) {
            return false;
        }

        return $this->isUnapproved() || $this->type === 'sick' || $this->start_date->isAfter(today());
    }

    /* ===== Overdue (the Head didn't answer in time) ===== */

    // The last working day before the leave starts: the Head should have answered by then.
    public function escalationDeadline(): Carbon
    {
        $day = $this->start_date->copy()->subDay()->startOfDay();

        while ($day->isWeekend() || Holiday::isHoliday($day)) {
            $day->subDay();
        }

        return $day;
    }

    // Still waiting for the Head (a new request, or a cancellation they decide)?
    public function isWaitingForHead(): bool
    {
        return $this->status === 'pending_head'
            || ($this->isCancelPending() && $this->cancelApprover() === 'head');
    }

    // Waiting for the Head, and the deadline has come: time to pass it to HR.
    public function isOverdueForHead(): bool
    {
        return $this->isWaitingForHead() && ! today()->lt($this->escalationDeadline());
    }

    // Passed to HR and still undecided: HR may decide it as well as the Head.
    public function isEscalated(): bool
    {
        return $this->escalated_at !== null && $this->isWaitingForHead();
    }

    // Number of working days this request covers (weekends and public holidays don't count).
    public function days(): int
    {
        return self::workingDaysBetween($this->start_date, $this->end_date);
    }

    // Monday–Friday days from $start to $end (inclusive), skipping public holidays.
    public static function workingDaysBetween($start, $end): int
    {
        $day = Carbon::parse($start)->startOfDay();
        $end = Carbon::parse($end)->startOfDay();
        $count = 0;

        while ($day->lte($end)) {
            if (! $day->isWeekend() && ! Holiday::isHoliday($day)) {
                $count++;
            }
            $day->addDay();
        }

        return $count;
    }

    // Filters shared by the All Leave page and its exports, so both always show the same rows.
    // Keys: search (name/email), department, status, type, from, to (Y-m-d).
    public const FILTERS = ['search', 'department', 'status', 'type', 'from', 'to'];

    public function scopeFilter($query, array $filters)
    {
        $filled = fn (string $key) => isset($filters[$key]) && $filters[$key] !== '';

        return $query
            ->when($filled('search'), fn ($q) => $q->whereHas('employee.user', fn ($u) => $u
                ->where(fn ($w) => $w
                    ->where('name', 'like', '%' . $filters['search'] . '%')
                    ->orWhere('email', 'like', '%' . $filters['search'] . '%'))))
            ->when($filled('department'), fn ($q) => $q->where('department_id', $filters['department']))
            ->when($filled('status'), fn ($q) => $q->where('status', $filters['status']))
            ->when($filled('type'), fn ($q) => $q->where('type', $filters['type']))
            // Date range keeps any leave that overlaps it.
            ->when($filled('from'), fn ($q) => $q->where('end_date', '>=', $filters['from']))
            ->when($filled('to'), fn ($q) => $q->where('start_date', '<=', $filters['to']));
    }

    // withTrashed: leave taken by someone who has since been removed stays in the records.
    public function employee()
    {
        return $this->belongsTo(Employee::class)->withTrashed();
    }

    public function department()
    {
        return $this->belongsTo(Department::class);
    }

    public function headApprover()
    {
        return $this->belongsTo(User::class, 'head_approved_by');
    }

    public function hrApprover()
    {
        return $this->belongsTo(User::class, 'hr_approved_by');
    }

    // Who approved or refused the cancellation.
    public function cancelDecider()
    {
        return $this->belongsTo(User::class, 'cancel_decided_by');
    }
}
