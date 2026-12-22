{{-- One line of Lead Dashboards → Activity: when, which client, what (the person is the group's heading) --}}
<tr wire:key="audit-{{ $entry->id }}" class="align-top">
    <td class="px-5 py-3 whitespace-nowrap text-[var(--text-secondary)]" style="width: 170px" title="{{ $entry->created_at->format('j M Y, g:i:s a') }}{{ $entry->ip_address ? ' · ' . $entry->ip_address : '' }}">
        {{ $entry->created_at->format('j M, g:i a') }}
        <span class="block text-[11px] text-[var(--text-muted)]">{{ $entry->created_at->diffForHumans() }}</span>
    </td>
    <td class="px-5 py-3 whitespace-nowrap" style="width: 220px">
        @if ($entry->lead_dashboard_id)
            <a href="{{ route('lead-dashboards.show', $entry->lead_dashboard_id) }}" wire:navigate class="text-gray-900 hover:text-[var(--accent-color)] hover:underline">{{ $entry->dashboard_name }}</a>
        @elseif ($entry->dashboard_name)
            <span class="text-[var(--text-muted)]" title="Deleted">{{ $entry->dashboard_name }} (deleted)</span>
        @else
            <span class="text-[var(--text-muted)]">—</span>
        @endif
    </td>
    <td class="px-5 py-3 text-[var(--text-secondary)]" style="min-width: 320px">
        <span class="font-semibold text-gray-900">{{ $entry->actionLabel() }}</span>
        @if ($entry->in_client_dashboard)<span class="ml-1 px-1.5 py-0.5 rounded text-[10px] font-bold border bg-blue-50 text-blue-700 border-blue-200" title="Inside the client dashboard, opened with Open">In client dashboard</span>@endif
        @if ($entry->description)<span class="block mt-0.5 break-words">{{ $entry->description }}</span>@endif
    </td>
</tr>
