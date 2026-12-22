<?php

namespace App\Services\LeadDashboard;

use App\Models\LeadDashboardLead;
use App\Models\LeadDashboardTask;
use App\Models\LeadDashboardUser;
use App\Notifications\LeadDashboard\TeamAlert;
use Carbon\CarbonInterface;

/**
 * Working a lead on the client dashboard, as in CRM-H: log calls, schedule tasks and tick them off. Everything
 * lands in the lead's history; a task given to someone else tells them (bell, and email if set up).
 */
class LeadWork
{
    /** Same outcomes as CRM-H's call logging */
    public const CALL_OUTCOMES = [
        'connected' => 'Connected',
        'no_answer' => 'No answer',
        'busy' => 'Busy',
        'left_voicemail' => 'Left voicemail',
        'wrong_number' => 'Wrong number',
        'failed' => 'Call failed',
    ];

    public const CALL_DIRECTIONS = ['outbound' => 'Outgoing', 'inbound' => 'Incoming'];

    /**
     * @param  array{outcome: string, direction: string, minutes?: ?int, notes?: ?string}  $call
     */
    public static function logCall(LeadDashboardLead $lead, array $call): void
    {
        $outcome = self::CALL_OUTCOMES[$call['outcome']] ?? $call['outcome'];
        $direction = self::CALL_DIRECTIONS[$call['direction']] ?? $call['direction'];
        $minutes = isset($call['minutes']) && $call['minutes'] !== '' && $call['minutes'] !== null ? (int) $call['minutes'] : null;

        LeadHistory::record($lead->lead_dashboard_id, $lead, 'call',
            trim(($call['notes'] ?? '') ?: ''),
            ['outcome' => $outcome, 'outcome_key' => $call['outcome'], 'direction' => $direction, 'minutes' => $minutes]);

        // A call made means the lead has been contacted
        if ($lead->status === 'new' && $call['direction'] === 'outbound') {
            LeadHistory::update($lead, ['status' => 'contacted']);
        }
    }

    public static function addTask(LeadDashboardLead|int|null $lead, int $dashboardId, array $data, LeadDashboardUser $actor): LeadDashboardTask
    {
        $leadModel = $lead instanceof LeadDashboardLead ? $lead : null;
        $task = LeadDashboardTask::create([
            'lead_dashboard_id' => $dashboardId,
            'lead_id' => $leadModel?->id,
            'title' => $data['title'],
            'type' => $data['type'] ?? 'call',
            'priority' => $data['priority'] ?? 'medium',
            'notes' => ($data['notes'] ?? null) ?: null,
            'due_at' => $data['due_at'] ?? null,
            'assigned_user_id' => $data['assigned_user_id'] ?? $actor->id,
            'created_by_user_id' => $actor->id,
        ]);

        $when = $task->due_at ? ' · due ' . $task->due_at->format('d M, H:i') : '';
        $who = $task->assignee && (int) $task->assignee->id !== (int) $actor->id ? ' for ' . $task->assignee->name : '';
        LeadHistory::record($dashboardId, $leadModel, 'task', 'Task scheduled' . $who . ': ' . $task->title . $when);

        if ($task->assignee && (int) $task->assignee->id !== (int) $actor->id) {
            TeamAlert::send($task->assignee, 'Task for you: ' . $task->title,
                collect(['From ' . $actor->name, $leadModel?->displayName(), $task->due_at ? 'Due ' . $task->due_at->format('d M, H:i') : null])->filter()->implode(' · '),
                $leadModel ? route('lead-portal.leads.index', [$leadModel->dashboard->slug, 'lead' => $leadModel->id]) : route('lead-portal.tasks', $actor->dashboard->slug));
        }

        return $task;
    }

    public static function completeTask(LeadDashboardTask $task, LeadDashboardUser $actor, bool $done = true): void
    {
        if ($done === (bool) $task->completed_at) {
            return;
        }
        $task->update(['completed_at' => $done ? now() : null, 'completed_by_user_id' => $done ? $actor->id : null]);
        LeadHistory::record($task->lead_dashboard_id, $task->lead, 'task', ($done ? 'Task done: ' : 'Task reopened: ') . $task->title);
    }

    /** "Today 15:00", "Tomorrow 09:30", "Thu 21 Nov, 11:00", "Overdue: 12 Nov" */
    public static function dueLabel(?CarbonInterface $due, bool $completed = false): ?string
    {
        if (! $due) {
            return null;
        }
        if (! $completed && $due->isPast() && ! $due->isToday()) {
            return 'Overdue · ' . $due->format('d M');
        }

        return match (true) {
            $due->isToday() => 'Today ' . $due->format('H:i'),
            $due->isTomorrow() => 'Tomorrow ' . $due->format('H:i'),
            default => $due->format('D d M, H:i'),
        };
    }
}
