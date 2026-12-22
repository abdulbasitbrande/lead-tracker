<?php

use Illuminate\Support\Carbon;
use Livewire\Volt\Component;

/**
 * New-lead bell on the client lead dashboard. Checks every 10 seconds; a lead that arrives pops up and
 * refreshes the page's numbers and list, with no reload.
 */
new class extends Component {
    public ?string $seenUntil = null;

    private function user()
    {
        return auth('lead_dashboard')->user();
    }

    public function mount(): void
    {
        $this->seenUntil = optional($this->user()?->notifications()->latest()->first())->created_at?->toIso8601String() ?? now()->toIso8601String();
    }

    public function check(): void
    {
        $user = $this->user();
        if (! $user) {
            return;
        }
        $since = Carbon::parse($this->seenUntil);
        $arrived = $user->unreadNotifications()->where('created_at', '>', $since)->latest()->take(5)->get();
        if ($arrived->isEmpty()) {
            return;
        }
        $this->seenUntil = $arrived->first()->created_at->toIso8601String();
        $latest = $arrived->first();
        $this->dispatch('lead-toast',
            title: $arrived->count() > 1 ? $arrived->count() . ' new leads' : ($latest->data['title'] ?? 'New lead'),
            message: $latest->data['message'] ?? '',
            url: $latest->data['url'] ?? null,
        );
        // Overview and lead list listen for this and refresh
        $this->dispatch('lead-received');
    }

    public function open(string $id)
    {
        $notification = $this->user()?->notifications()->find($id);
        if (! $notification) {
            return null;
        }
        $notification->markAsRead();
        $url = $notification->data['url'] ?? null;
        $slug = $this->user()->dashboard?->slug;

        // Only links into this dashboard
        return $url && $slug && str_starts_with($url, route('lead-portal.home', $slug)) ? $this->redirect($url, navigate: true) : null;
    }

    public function markAllRead(): void
    {
        $this->user()?->unreadNotifications->markAsRead();
    }

    public function with(): array
    {
        $user = $this->user();

        return [
            'unread' => $user ? $user->unreadNotifications()->count() : 0,
            'items' => $user ? $user->notifications()->latest()->take(8)->get() : collect(),
        ];
    }
}; ?>

<div wire:poll.10s.keep-alive="check" x-data="{ open: false }" @click.outside="open = false" class="relative">
    {{-- Same look as the CRM bell (livewire/system/notification-bell) --}}
    <button @click="open = !open" class="w-10 h-10 rounded-full flex items-center justify-center hover:bg-gray-50 text-[var(--text-secondary)] relative transition-all duration-200 focus:outline-none" aria-label="Notifications">
        <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 17h5l-1.405-1.405A2.032 2.032 0 0118 14.158V11a6.002 6.002 0 00-4-5.659V5a2 2 0 10-4 0v.341C7.67 6.165 6 8.388 6 11v3.159c0 .538-.214 1.055-.595 1.436L4 17h5m6 0v1a3 3 0 11-6 0v-1m6 0H9"/></svg>
        @if ($unread > 0)
            <span class="absolute top-2 right-2 w-4 h-4 rounded-full bg-blue-500 border-2 border-white text-[9px] font-black text-white flex items-center justify-center animate-pulse">{{ $unread > 9 ? '9+' : $unread }}</span>
        @endif
    </button>
    <div x-show="open" x-cloak
        x-transition:enter="transition ease-out duration-200" x-transition:enter-start="opacity-0 translate-y-1" x-transition:enter-end="opacity-100 translate-y-0"
        class="fixed sm:absolute left-4 right-4 sm:left-auto sm:right-0 top-16 sm:top-auto sm:mt-3 sm:w-80 bg-white rounded-2xl shadow-2xl border border-gray-100 z-50 overflow-hidden">
        <div class="px-5 py-4 border-b border-gray-50 flex items-center justify-between bg-gray-50/50">
            <h3 class="text-xs font-black text-gray-900 uppercase tracking-widest">Notifications</h3>
            @if ($unread > 0)
                <button wire:click="markAllRead" class="text-[10px] font-bold text-blue-600 hover:text-blue-800 transition-colors">Mark all as read</button>
            @endif
        </div>
        <div class="max-h-[400px] overflow-y-auto custom-scrollbar">
            @forelse ($items as $item)
                <div wire:click="open('{{ $item->id }}')" wire:key="n-{{ $item->id }}" class="px-5 py-4 border-b border-gray-50 hover:bg-gray-50 transition-colors cursor-pointer">
                    <div class="flex gap-3">
                        <div class="w-2 h-2 rounded-full bg-blue-500 mt-1.5 flex-shrink-0 {{ $item->read_at ? 'opacity-0' : '' }}"></div>
                        <div class="flex-1 min-w-0">
                            <p class="text-[12px] font-bold text-gray-900 leading-snug truncate">{{ $item->data['title'] ?? 'Notification' }}</p>
                            <p class="text-[11px] text-gray-500 truncate">{{ $item->data['message'] ?? '' }}</p>
                            <p class="text-[10px] text-gray-400 mt-1 font-medium">{{ $item->created_at->diffForHumans() }}</p>
                        </div>
                    </div>
                </div>
            @empty
                <div class="py-12 px-5 text-center">
                    <div class="w-12 h-12 rounded-full bg-gray-50 flex items-center justify-center mx-auto mb-3 text-gray-300">
                        <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 17h5l-1.405-1.405A2.032 2.032 0 0118 14.158V11a6.002 6.002 0 00-4-5.659V5a2 2 0 10-4 0v.341C7.67 6.165 6 8.388 6 11v3.159c0 .538-.214 1.055-.595 1.436L4 17h5m6 0v1a3 3 0 11-6 0v-1m6 0H9"/></svg>
                    </div>
                    <p class="text-xs font-bold text-gray-500">No notifications yet</p>
                    <p class="text-[11px] text-gray-400 mt-1">New leads will show up here.</p>
                </div>
            @endforelse
        </div>
    </div>
</div>
