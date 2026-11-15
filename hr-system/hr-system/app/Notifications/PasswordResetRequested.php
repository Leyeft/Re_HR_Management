<?php

namespace App\Notifications;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

/**
 * To HR & Admin (only Admins for an Admin's account): someone asked for their password to
 * be reset from the sign-in page. Shown under the bell; opens the Password requests page.
 */
class PasswordResetRequested extends Notification
{
    use Queueable;

    public function __construct(public User $user)
    {
    }

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toArray(object $notifiable): array
    {
        return [
            'event' => 'password_reset_requested',
            'title' => 'Password reset requested',
            'message' => "{$this->user->name} ({$this->user->email}) asked for their password to be reset. Confirm it's really them before resetting it.",
            'url' => '/hr/password-requests',
            'actor' => $this->user->name,
        ];
    }
}
