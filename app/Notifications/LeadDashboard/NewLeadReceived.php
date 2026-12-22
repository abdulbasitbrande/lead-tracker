<?php

namespace App\Notifications\LeadDashboard;

use App\Models\LeadDashboardLead;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * A new lead arrived on a client's lead dashboard. Sent synchronously (not queued).
 */
class NewLeadReceived extends Notification
{
    use Queueable;

    public function __construct(public LeadDashboardLead $lead, public array $channels = ['database'])
    {
    }

    public function via(object $notifiable): array
    {
        return $this->channels;
    }

    private function url(): string
    {
        return route('lead-portal.leads.index', [$this->lead->dashboard->slug, 'lead' => $this->lead->id]);
    }

    private function summary(): string
    {
        return collect([
            $this->lead->lead_source,
            $this->lead->service_interest,
            $this->lead->utm_campaign ? 'Campaign: ' . $this->lead->utm_campaign : null,
        ])->filter()->implode(' · ') ?: 'From your landing page';
    }

    public function toArray(object $notifiable): array
    {
        return [
            'title' => 'New lead: ' . $this->lead->displayName(),
            'message' => $this->summary(),
            'url' => $this->url(),
            'lead_id' => $this->lead->id,
            'lead_dashboard_id' => $this->lead->lead_dashboard_id,
        ];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $lead = $this->lead;
        $mail = (new MailMessage)
            ->subject('New lead for ' . $lead->dashboard->name . ': ' . $lead->displayName())
            ->greeting('You have a new lead')
            ->line('**Name:** ' . ($lead->name ?: '–'))
            ->line('**Phone:** ' . ($lead->phone ?: '–'))
            ->line('**Email:** ' . ($lead->email ?: '–'));

        if ($lead->service_interest) {
            $mail->line('**Interested in:** ' . $lead->service_interest);
        }
        if ($lead->comments) {
            $mail->line('**Message:** ' . \Illuminate\Support\Str::limit($lead->comments, 500));
        }
        if ($lead->utm_campaign || $lead->utm_source) {
            $mail->line('**Campaign:** ' . collect([$lead->utm_source, $lead->utm_campaign])->filter()->implode(' / '));
        }

        return $mail->action('Open lead', $this->url())
            ->line('Update its status and follow-ups on your lead dashboard.');
    }
}
