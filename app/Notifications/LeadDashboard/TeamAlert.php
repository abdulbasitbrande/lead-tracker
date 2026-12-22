<?php

namespace App\Notifications\LeadDashboard;

use App\Models\LeadDashboardUser;
use App\Services\LeadDashboard\NewLeadNotifier;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Tells a client team member something is theirs (a lead assigned to them, a task given to them). In the
 * dashboard always (bell + pop-up); by email too when the CRM has a mailer and they have an email address.
 * Sent synchronously (no queue worker).
 */
class TeamAlert extends Notification
{
    use Queueable;

    public function __construct(public string $title, public string $message, public string $url, public array $channels = ['database'])
    {
    }

    public static function send(LeadDashboardUser $user, string $title, string $message, string $url): void
    {
        if (! $user->is_active) {
            return;
        }
        rescue(fn () => $user->notifyNow(new self($title, $message, $url, ['database'])), report: true);
        if (NewLeadNotifier::mailConfigured() && $user->email_new_leads && filled($user->email)) {
            defer(fn () => rescue(fn () => $user->notifyNow(new self($title, $message, $url, ['mail'])), report: true));
        }
    }

    public function via(object $notifiable): array
    {
        return $this->channels;
    }

    public function toArray(object $notifiable): array
    {
        return ['title' => $this->title, 'message' => $this->message, 'url' => $this->url];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)->subject($this->title)->line($this->title)->line($this->message)->action('Open', $this->url);
    }
}
