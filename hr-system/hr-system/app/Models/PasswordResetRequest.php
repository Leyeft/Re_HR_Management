<?php

namespace App\Models;

use App\Models\Concerns\LogsActivity;
use Illuminate\Database\Eloquent\Model;

/**
 * Someone asked HR to reset their password from the sign-in page.
 *
 * - status: pending → done (HR gave a temporary password) or dismissed (HR closed it,
 *   e.g. they couldn't confirm who asked).
 * - Only created for an email that matches an account; at most one pending per account.
 * - The temporary password is never stored here (or anywhere in plain text).
 */
class PasswordResetRequest extends Model
{
    use LogsActivity;

    protected $fillable = ['user_id', 'status', 'ip_address', 'handled_by', 'handled_at'];

    protected $casts = ['handled_at' => 'datetime'];

    // e.g. "#3 (Bobby Lim)" in the activity log.
    public function activityLabel(): string
    {
        return "#{$this->id} ({$this->user?->name})";
    }

    // withTrashed: the history still shows who it was if the account is removed later.
    public function user()
    {
        return $this->belongsTo(User::class)->withTrashed();
    }

    public function handler()
    {
        return $this->belongsTo(User::class, 'handled_by')->withTrashed();
    }
}
