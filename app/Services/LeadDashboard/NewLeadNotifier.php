<?php

namespace App\Services\LeadDashboard;

use App\Models\LeadDashboardLead;
use App\Notifications\LeadDashboard\NewLeadReceived;
use Illuminate\Support\Facades\Notification;

/**
 * Tells the client about a new lead: always in the dashboard (bell + pop-up, no reload needed), and by
 * email when the CRM has a real mailer configured. Sent synchronously (no queue worker in production);
 * the emails go out after the landing page has had its response.
 */
class NewLeadNotifier
{
    /** A mailer that actually delivers (not "log" or "array") */
    public static function mailConfigured(): bool
    {
        $mailer = (string) config('mail.default');
        if (in_array($mailer, ['log', 'array', ''], true)) {
            return false;
        }
        if (config("mail.mailers.$mailer.transport") === 'smtp') {
            return filled(config("mail.mailers.$mailer.host"));
        }

        return true;
    }

    public static function send(LeadDashboardLead $lead): void
    {
        $dashboard = $lead->dashboard;
        // Owners, heads of sales and qualifiers sort incoming leads; sales managers hear when one is assigned to them
        $users = $dashboard->users()->where('is_active', true)->get()->filter->getsNewLeadAlerts()->values();

        foreach ($users as $user) {
            rescue(fn () => $user->notifyNow(new NewLeadReceived($lead, ['database'])), report: true);
        }

        if (! self::mailConfigured()) {
            return;
        }

        $emails = $users->filter(fn ($u) => $u->email_new_leads && filled($u->email))->pluck('email')
            ->merge($dashboard->notify_emails ?? [])
            ->map(fn ($e) => mb_strtolower(trim($e)))
            ->filter(fn ($e) => filter_var($e, FILTER_VALIDATE_EMAIL))
            ->unique()
            ->values();

        if ($emails->isEmpty()) {
            return;
        }

        defer(function () use ($lead, $emails) {
            foreach ($emails as $email) {
                rescue(fn () => Notification::route('mail', $email)->notifyNow(new NewLeadReceived($lead, ['mail'])), report: true);
            }
        });
    }
}
