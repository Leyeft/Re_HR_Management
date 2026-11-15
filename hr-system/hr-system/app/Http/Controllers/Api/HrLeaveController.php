<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\LeaveFilterRequest;
use App\Http\Requests\Api\RejectLeaveRequest;
use App\Http\Resources\LeaveRequestResource;
use App\Models\LeaveRequest;
use App\Services\LeaveService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * Step 2 of leave approval: HR (Admin may also sign off). Routes use `role:admin,hr`.
 */
class HrLeaveController extends Controller
{
    public function __construct(private LeaveService $leave)
    {
    }

    // GET /api/hr/leave-requests?search=&department=&status=&type=&from=&to=&per_page=
    // Only requests that reached HR (a Head approved them, they skipped the Head, or the Head
    // didn't answer by the day before the leave and it was escalated).
    // Requests waiting on HR come first, then newest first.
    public function index(LeaveFilterRequest $request): AnonymousResourceCollection
    {
        $leaves = LeaveRequest::with(['employee.user', 'employee.department', 'headApprover', 'hrApprover'])
            ->reachedHr()
            ->filter($request->validated())
            ->orderByRaw("CASE WHEN status = 'pending_hr' OR (status = 'pending_head' AND escalated_at IS NOT NULL) THEN 0 ELSE 1 END")
            ->latest()
            ->paginate($request->integer('per_page', 10))
            ->withQueryString()
            ->through(function ($leave) {
                $leave->employee?->setAttribute('leave_summary', $leave->employee->leaveSummary());

                return $leave;
            });

        return LeaveRequestResource::collection($leaves);
    }

    // POST /api/hr/leave-requests/{leave}/approve — the final sign-off.
    public function approve(Request $request, LeaveRequest $leave): LeaveRequestResource
    {
        $leave = $this->leave->hrApprove($request->user(), $leave);

        return (new LeaveRequestResource($leave))->additional(['message' => 'Leave approved.']);
    }

    // POST /api/hr/leave-requests/{leave}/reject
    public function reject(RejectLeaveRequest $request, LeaveRequest $leave): LeaveRequestResource
    {
        $leave = $this->leave->hrReject($request->user(), $leave, $request->validated('rejection_reason'));

        return (new LeaveRequestResource($leave))->additional(['message' => 'Leave rejected.']);
    }

    // POST /api/hr/leave-requests/{leave}/cancellation/approve — for a Head's own leave or a
    // department with no Head (otherwise the Head decides).
    public function approveCancel(Request $request, LeaveRequest $leave): LeaveRequestResource
    {
        $leave = $this->leave->approveCancel($request->user(), $leave, 'hr');

        return (new LeaveRequestResource($leave))->additional(['message' => 'Cancellation approved.']);
    }

    // POST /api/hr/leave-requests/{leave}/cancellation/reject
    public function rejectCancel(RejectLeaveRequest $request, LeaveRequest $leave): LeaveRequestResource
    {
        $leave = $this->leave->rejectCancel($request->user(), $leave, 'hr', $request->validated('rejection_reason'));

        return (new LeaveRequestResource($leave))->additional(['message' => 'Cancellation refused. The leave still stands.']);
    }
}
