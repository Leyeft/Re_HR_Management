<?php

namespace App\Notifications;

use App\Models\LeaveRequest;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

/**
 * In-app notification about a leave request (stored in the notifications table,
 * shown under the bell in the SPA).
 *
 * Events:
 *   submitted  → the department Head: someone asked for leave
 *   needs_hr   → HR & Admin: a request is ready for the final sign-off
 *   approved   → the employee
 *   rejected   → the employee (with the reason)
 *   cancelled  → whoever was due to act on it (request nobody had approved yet)
 *   cancel_requested  → the Head (or HR): approve or refuse cancelling approved leave
 *   cancel_approved   → the employee
 *   cancel_rejected   → the employee (with the reason; the leave still stands)
 *   cancelled_by_head → HR & Admin: the Head approved a cancellation
 *   escalated    → HR & Admin: the Head didn't answer by the day before the leave; HR may decide
 *   overdue_head → the Head: warning that they missed it and it was passed to HR
 *
 * Email can be added later by returning ['database', 'mail'] from via() and adding toMail().
 */
class LeaveUpdate extends Notification
{
    use Queueable;

    public function __construct(
        public LeaveRequest $leave,
        public string $event,
        public ?string $actorName = null,
    ) {
    }

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toArray(object $notifiable): array
    {
        $leave = $this->leave;
        $who = $leave->employee?->user?->name ?? 'Someone';
        $days = $leave->days();
        $what = sprintf(
            '%d working day%s of %s leave (%s → %s)',
            $days,
            $days === 1 ? '' : 's',
            $leave->type,
            $leave->start_date->format('j M'),
            $leave->end_date->format('j M Y')
        );

        // For the overdue events: a new request, or a cancellation of approved leave?
        $item = $leave->isCancelPending() ? "request to cancel {$what}" : "request for {$what}";
        $starts = $leave->start_date->format('j M');

        [$title, $message, $url] = match ($this->event) {
            'submitted' => ['New leave request', "{$who} asked for {$what}.", '/approvals'],
            'needs_hr' => ['Leave ready for sign-off', "{$who}'s request for {$what} is waiting for HR.", '/hr/leave?status=pending_hr'],
            'approved' => ['Leave approved', "Your request for {$what} was approved.", '/leave'],
            'rejected' => ['Leave rejected', "Your request for {$what} was rejected: {$leave->rejection_reason}", '/leave'],
            'cancelled' => ['Leave cancelled', "{$who} cancelled their request for {$what}.", '/leave'],
            'cancel_requested' => [
                'Cancellation to approve',
                "{$who} asked to cancel {$what}: {$leave->cancellation_reason}",
                in_array($notifiable->role ?? null, ['hr', 'admin'], true) ? '/hr/leave' : '/approvals',
            ],
            'cancel_approved' => ['Cancellation approved', "Your {$what} is cancelled. The days are back in your balance.", '/leave'],
            'cancel_rejected' => ['Cancellation refused', "Your request to cancel {$what} was refused: {$leave->cancel_rejection_reason}. The leave still stands.", '/leave'],
            'cancelled_by_head' => ['Leave cancelled', "{$who} cancelled {$what}. Approved by Head {$this->actorName}.", '/hr/leave?status=cancelled'],
            'escalated' => ['Overdue: Head didn\'t respond', "{$who}'s {$item} is still waiting for their Head, and the leave starts on {$starts}. You can now decide it.", '/hr/leave'],
            'overdue_head' => ['Overdue: passed to HR', "You didn't respond to {$who}'s {$item} before the deadline (the leave starts on {$starts}). It has been passed to HR. You can still decide it until HR does.", '/approvals'],
        };

        return [
            'event' => $this->event,
            'leave_request_id' => $leave->id,
            'title' => $title,
            'message' => $message,
            'url' => $url, // SPA path to open when clicked
            'actor' => $this->actorName,
        ];
    }
}
