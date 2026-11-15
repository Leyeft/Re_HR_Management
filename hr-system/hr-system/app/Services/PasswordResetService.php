<?php

namespace App\Services;

use App\Exceptions\BusinessRuleException;
use App\Models\ActivityLog;
use App\Models\PasswordResetRequest;
use App\Models\User;
use App\Notifications\PasswordResetRequested;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

/**
 * "Ask HR to reset my password", for people who can't use the email link.
 *
 * 1. requestReset(): the sign-in page sends an email. Only if it matches an account (not a
 *    removed one) is a request created and HR/Admin notified. The caller always shows the
 *    same message, so nobody can find out which emails have accounts. Unknown emails are
 *    only written to the activity log, so HR can spot someone guessing.
 * 2. HR confirms who it is (in person or by phone), then reset() gives a system-generated
 *    temporary password, shown to HR once and never stored in plain text.
 * 3. The account is flagged must_change_password: the person must choose their own password
 *    before using anything else (EnsurePasswordChanged middleware).
 *
 * Only an Admin resets an Admin's password; nobody resets their own here.
 */
class PasswordResetService
{
    public function requestReset(string $email, ?string $ip): void
    {
        $user = User::where('email', $email)->first(); // removed accounts don't match

        if (! $user) {
            ActivityLog::record('password', 'Password reset requested for an unknown email: ' . Str::limit($email, 100));

            return;
        }

        // One open request per account: asking again doesn't notify HR again.
        $open = PasswordResetRequest::where('user_id', $user->id)->where('status', 'pending')->first();
        if ($open) {
            $open->touch();

            return;
        }

        PasswordResetRequest::create(['user_id' => $user->id, 'ip_address' => $ip]);

        Notification::send($this->handlersFor($user), new PasswordResetRequested($user));
    }

    // Returns the temporary password (to show HR once). Used for a request, or straight from
    // the employee's page; either way, every open request for the account is closed.
    public function reset(User $actor, User $target): string
    {
        $this->ensureCanReset($actor, $target);

        $temporary = self::temporaryPassword();

        $target->forceFill([
            'password' => $temporary, // hashed by the model's cast
            'must_change_password' => true,
            'remember_token' => Str::random(60),
        ])->save();

        // API tokens (Postman etc.) stop working; the person signs in again.
        $target->tokens()->delete();

        PasswordResetRequest::where('user_id', $target->id)->where('status', 'pending')
            ->get()
            ->each(fn (PasswordResetRequest $r) => $r->update(['status' => 'done', 'handled_by' => $actor->id, 'handled_at' => now()]));

        ActivityLog::record('password', "Reset the password of {$target->name} (temporary password given)", $target);

        return $temporary;
    }

    // HR closes a request without resetting (e.g. they couldn't confirm who asked).
    public function dismiss(User $actor, PasswordResetRequest $request): PasswordResetRequest
    {
        $this->ensureCanReset($actor, $request->user);

        if ($request->status !== 'pending') {
            throw new BusinessRuleException('This request has already been handled.', 'wrong_stage');
        }

        $request->update(['status' => 'dismissed', 'handled_by' => $actor->id, 'handled_at' => now()]);

        return $request;
    }

    public function ensureCanReset(User $actor, User $target): void
    {
        if (! in_array($actor->role, ['hr', 'admin'], true)) {
            abort(403);
        }

        if ($target->role === 'admin' && $actor->role !== 'admin') {
            abort(403, 'Only an Admin can reset an Admin\'s password.');
        }

        if ($actor->id === $target->id) {
            throw new BusinessRuleException('You can\'t reset your own password here. Use Change password in your profile.', 'own_account');
        }

        if ($target->trashed()) {
            throw new BusinessRuleException('This account has been removed. Restore it first.', 'account_removed');
        }
    }

    // Who can act on a request for this account: Admins for an Admin, otherwise HR and Admin.
    private function handlersFor(User $user): Collection
    {
        return User::whereIn('role', $user->role === 'admin' ? ['admin'] : ['hr', 'admin'])
            ->whereKeyNot($user->id)
            ->get();
    }

    // 10 characters, easy to read out and type: no 0/O, 1/l/I.
    public static function temporaryPassword(): string
    {
        $chars = 'abcdefghjkmnpqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        $password = '';
        for ($i = 0; $i < 10; $i++) {
            $password .= $chars[random_int(0, strlen($chars) - 1)];
        }

        return $password;
    }
}
