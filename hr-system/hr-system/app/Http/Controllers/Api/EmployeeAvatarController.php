<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\UploadAvatarRequest;
use App\Http\Resources\EmployeeResource;
use App\Models\Employee;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;

/**
 * Profile photos (Admin/HR). People can't change their own photo, name or email;
 * HR does it here and on the Employees page. Only an Admin can change an Admin's photo.
 */
class EmployeeAvatarController extends Controller
{
    // POST /api/employees/{employee}/avatar (multipart: avatar) — replaces any previous photo.
    public function store(UploadAvatarRequest $request, Employee $employee): EmployeeResource
    {
        Gate::authorize('manage', $employee);

        $user = $employee->user;
        $old = $user->avatar_path;

        // Stored under a random name (never the uploaded file name) on the avatar disk.
        $path = $request->file('avatar')->store('avatars', config('filesystems.avatar_disk'));
        $user->forceFill(['avatar_path' => $path])->save();

        if ($old) {
            Storage::disk(config('filesystems.avatar_disk'))->delete($old);
        }

        return (new EmployeeResource($employee->load(['user', 'department', 'skills'])))
            ->additional(['message' => 'Profile photo updated.']);
    }

    // DELETE /api/employees/{employee}/avatar
    public function destroy(Employee $employee): EmployeeResource
    {
        Gate::authorize('manage', $employee);

        $user = $employee->user;

        if ($user->avatar_path) {
            Storage::disk(config('filesystems.avatar_disk'))->delete($user->avatar_path);
            $user->forceFill(['avatar_path' => null])->save();
        }

        return (new EmployeeResource($employee->load(['user', 'department', 'skills'])))
            ->additional(['message' => 'Profile photo removed.']);
    }
}
