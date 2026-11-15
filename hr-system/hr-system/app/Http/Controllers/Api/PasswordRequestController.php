<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\PasswordResetRequest;
use App\Services\PasswordResetService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * "Ask HR to reset my password" (see PasswordResetService).
 *
 *   POST /api/auth/reset-requests                  guest: ask (same answer for any email)
 *   GET  /api/password-requests                    HR/Admin: list (open ones first)
 *   POST /api/password-requests/{id}/reset         HR/Admin: give a temporary password
 *   POST /api/password-requests/{id}/dismiss       HR/Admin: close without resetting
 *   POST /api/employees/{employee}/reset-password  HR/Admin: reset straight from the employee page
 */
class PasswordRequestController extends Controller
{
    public function __construct(private PasswordResetService $resets)
    {
    }

    // POST /api/auth/reset-requests — always the same answer, so it can't be used to find out
    // which emails have accounts.
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate(
            ['email' => ['required', 'email', 'max:255']],
            ['email.required' => 'Please enter your work email.', 'email.email' => 'Please enter a valid email address.'],
        );

        $this->resets->requestReset($data['email'], $request->ip());

        return response()->json([
            'message' => 'If this email belongs to an account, HR has been notified. Please contact HR so they can confirm it\'s you and give you a temporary password.',
        ]);
    }

    // GET /api/password-requests?status=pending|done|dismissed&per_page=
    // HR doesn't see requests for Admin accounts (only an Admin can act on those).
    public function index(Request $request): JsonResponse
    {
        $request->validate(['status' => ['nullable', 'in:pending,done,dismissed']]);
        $isAdmin = $request->user()->role === 'admin';

        $page = PasswordResetRequest::with(['user.employee.department', 'handler'])
            ->when(! $isAdmin, fn ($q) => $q->whereHas('user', fn ($u) => $u->withTrashed()->where('role', '!=', 'admin')))
            ->when($request->query('status'), fn ($q, $s) => $q->where('status', $s))
            ->orderByRaw("CASE WHEN status = 'pending' THEN 0 ELSE 1 END")
            ->latest('updated_at')
            ->paginate($request->integer('per_page', 10))
            ->withQueryString();

        return response()->json([
            'data' => $page->getCollection()->map(fn (PasswordResetRequest $r) => $this->present($r))->values(),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
            ],
        ]);
    }

    // POST /api/password-requests/{passwordRequest}/reset
    public function reset(Request $request, PasswordResetRequest $passwordRequest): JsonResponse
    {
        $temporary = $this->resets->reset($request->user(), $passwordRequest->user);

        return $this->temporaryResponse($passwordRequest->user->name, $temporary, $this->present($passwordRequest->fresh(['user.employee.department', 'handler'])));
    }

    // POST /api/password-requests/{passwordRequest}/dismiss
    public function dismiss(Request $request, PasswordResetRequest $passwordRequest): JsonResponse
    {
        $passwordRequest = $this->resets->dismiss($request->user(), $passwordRequest);

        return response()->json([
            'data' => $this->present($passwordRequest->fresh(['user.employee.department', 'handler'])),
            'message' => 'Request closed without resetting the password.',
        ]);
    }

    // POST /api/employees/{employee}/reset-password — e.g. the person is at the HR desk.
    public function resetEmployee(Request $request, Employee $employee): JsonResponse
    {
        $temporary = $this->resets->reset($request->user(), $employee->user);

        return $this->temporaryResponse($employee->user->name, $temporary);
    }

    // The temporary password is in this response only: it isn't stored anywhere readable.
    private function temporaryResponse(string $name, string $temporary, ?array $data = null): JsonResponse
    {
        return response()->json([
            'data' => $data,
            'temporary_password' => $temporary,
            'message' => "Password reset. Give {$name} the temporary password; they must choose a new one when they sign in.",
        ]);
    }

    private function present(PasswordResetRequest $r): array
    {
        return [
            'id' => $r->id,
            'status' => $r->status,
            'user' => [
                'id' => $r->user?->id,
                'name' => $r->user?->name,
                'email' => $r->user?->email,
                'role' => $r->user?->role,
                'removed' => (bool) $r->user?->trashed(),
            ],
            'employee' => $r->user?->employee ? [
                'id' => $r->user->employee->id,
                'employee_code' => $r->user->employee->employee_code,
                'department' => $r->user->employee->department?->name,
            ] : null,
            'ip_address' => $r->ip_address,
            'requested_at' => $r->created_at?->toIso8601String(),
            'last_asked_at' => $r->updated_at?->toIso8601String(),
            'handled_by' => $r->handler?->name,
            'handled_at' => $r->handled_at?->toIso8601String(),
        ];
    }
}
