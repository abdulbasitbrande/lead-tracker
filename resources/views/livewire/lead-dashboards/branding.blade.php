<?php

use App\Models\Organization;
use App\Services\LeadDashboard\LeadAudit;
use App\Services\LeadDashboard\LeadDashboardAccess;
use App\Support\Branding;
use Illuminate\Support\Facades\Storage;
use Livewire\Attributes\Layout;
use Livewire\Volt\Component;
use Livewire\WithFileUploads;

/**
 * Lead Dashboards → Branding: the agency's name, logo, browser-tab icon and privacy policy link, as clients see
 * them on their sign-in page, in emails' wording and on browser tabs (App\Support\Branding). Admins only. The CRM
 * had this under its settings ("Branding"); the .env values (config/branding.php) show until something is saved.
 */
new #[Layout('layouts.admin')] class extends Component {
    use WithFileUploads;

    public string $brandName = '';
    public string $privacyUrl = '';

    public $logo = null;
    public $favicon = null;

    public function mount(): void
    {
        $org = $this->org();
        $this->brandName = (string) $org->brand_name;
        $this->privacyUrl = (string) $org->privacy_url;
    }

    private function org(): Organization
    {
        $user = auth('web')->user();
        abort_unless(LeadDashboardAccess::seesAll($user), 403);

        return Organization::findOrFail($user->org_id);
    }

    public function save(): void
    {
        $org = $this->org();
        $this->brandName = trim($this->brandName);
        $this->privacyUrl = trim($this->privacyUrl);
        $this->validate([
            'brandName' => 'nullable|string|max:190',
            'privacyUrl' => ['nullable', 'url:http,https', 'max:500'],
            // Pictures only (not SVG, which can carry scripts); 1 MB as in the CRM
            'logo' => 'nullable|image|mimes:png,jpg,jpeg,webp,gif|max:1024',
            'favicon' => 'nullable|file|mimes:png,ico,jpg,jpeg,webp,gif|max:512',
        ], ['privacyUrl.url' => 'Enter the full link, starting with https://'], ['brandName' => 'name', 'privacyUrl' => 'privacy policy link', 'favicon' => 'icon']);

        $changes = ['brand_name' => $this->brandName ?: null, 'privacy_url' => $this->privacyUrl ?: null];
        foreach (['logo' => 'logo_path', 'favicon' => 'favicon_path'] as $field => $column) {
            if ($this->{$field}) {
                $old = $org->{$column};
                $changes[$column] = $this->{$field}->store(Branding::FILES, 'public');
                $this->forget($old);
            }
        }
        $org->update($changes);
        Branding::forget();
        $this->reset('logo', 'favicon');
        LeadAudit::record('settings', 'Changed the branding (name, logo, icon or privacy policy link)');
        $this->dispatch('toast', message: 'Branding saved');
    }

    /** Back to the logo or icon from .env (or none) */
    public function remove(string $which): void
    {
        $org = $this->org();
        $column = ['logo' => 'logo_path', 'favicon' => 'favicon_path'][$which] ?? null;
        abort_unless($column, 404);
        $this->forget($org->{$column});
        $org->update([$column => null]);
        Branding::forget();
        LeadAudit::record('settings', 'Removed the ' . ($which === 'logo' ? 'logo' : 'browser-tab icon'));
        $this->dispatch('toast', message: 'Removed');
    }

    private function forget(?string $path): void
    {
        if ($path && str_starts_with($path, Branding::FILES . '/')) {
            Storage::disk('public')->delete($path);
        }
    }

    public function with(): array
    {
        $org = $this->org();

        return [
            'org' => $org,
            'savedLogo' => Branding::mediaUrl($org->logo_path),
            'savedIcon' => Branding::mediaUrl($org->favicon_path),
            'shownName' => Branding::title(),
            'fallbackName' => (string) (config('branding.agency') ?: config('app.name', 'Lead Tracker')),
        ];
    }

    public function rendering($view): void
    {
        $view->title('Branding');
    }
}; ?>

<div class="p-4 sm:p-8 w-full">
    @php $input = 'w-full px-4 py-2.5 bg-white text-gray-900 border border-[var(--glass-border)] focus:border-blue-500 rounded-xl text-sm focus:ring-0'; $label = 'block text-xs font-bold uppercase tracking-wider text-[var(--text-muted)] mb-1.5'; $button = 'px-5 py-2.5 bg-[var(--accent-color)] text-white text-sm font-bold rounded-xl hover:opacity-90 disabled:opacity-50'; $file = 'block w-full text-sm text-[var(--text-secondary)] file:mr-3 file:py-2 file:px-4 file:rounded-xl file:border-0 file:text-sm file:font-semibold file:bg-[var(--accent-light)] file:text-[var(--accent-color)]'; @endphp
    <div class="max-w-2xl space-y-5">
        <div>
            <h1 class="text-3xl font-bold tracking-tight text-gray-900">Branding</h1>
            <p class="text-[15px] text-[var(--text-secondary)] mt-1 font-medium">Your agency's name, logo and icon as clients see them on their sign-in page and browser tab.</p>
        </div>

        <form wire:submit="save" class="glass-card p-6 space-y-5">
            <div>
                <label class="{{ $label }}" for="brand-name">Agency name</label>
                <input id="brand-name" wire:model="brandName" type="text" maxlength="190" placeholder="{{ $fallbackName }}" class="{{ $input }}">
                <p class="text-xs text-[var(--text-muted)] mt-1">Shown now: <b>{{ $shownName }}</b>. Leave empty to use “{{ $fallbackName }}”.</p>
                @error('brandName')<p class="text-xs text-rose-600 mt-1">{{ $message }}</p>@enderror
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-5">
                <div>
                    <label class="{{ $label }}" for="brand-logo">Logo</label>
                    <div class="h-24 rounded-xl border border-dashed border-[var(--glass-border)] bg-white flex items-center justify-center overflow-hidden mb-2">
                        @if ($savedLogo)
                            <img src="{{ $savedLogo }}" alt="Current logo" class="max-h-16 max-w-[80%] object-contain">
                        @else
                            <span class="text-xs text-[var(--text-muted)]">No logo uploaded; the USEO Lead Tracker logo is shown</span>
                        @endif
                    </div>
                    <input id="brand-logo" wire:model="logo" type="file" accept="image/png,image/jpeg,image/webp,image/gif" class="{{ $file }}">
                    <p class="text-xs text-[var(--text-muted)] mt-1" wire:loading wire:target="logo">Uploading…</p>
                    <p class="text-xs text-[var(--text-muted)] mt-1">PNG, JPG, WebP or GIF, up to 1 MB.</p>
                    @error('logo')<p class="text-xs text-rose-600 mt-1">{{ $message }}</p>@enderror
                    @if ($org->logo_path)
                        <button type="button" wire:click="remove('logo')" wire:confirm="Remove the logo?" class="mt-1 text-xs font-semibold text-rose-600 hover:underline">Remove logo</button>
                    @endif
                </div>
                <div>
                    <label class="{{ $label }}" for="brand-icon">Browser-tab icon</label>
                    <div class="h-24 rounded-xl border border-dashed border-[var(--glass-border)] bg-white flex items-center justify-center overflow-hidden mb-2">
                        @if ($savedIcon)
                            <img src="{{ $savedIcon }}" alt="Current icon" class="h-10 w-10 object-contain">
                        @else
                            <span class="text-xs text-[var(--text-muted)]">Using the standard icon</span>
                        @endif
                    </div>
                    <input id="brand-icon" wire:model="favicon" type="file" accept="image/png,image/x-icon,image/jpeg,image/webp,image/gif,.ico" class="{{ $file }}">
                    <p class="text-xs text-[var(--text-muted)] mt-1" wire:loading wire:target="favicon">Uploading…</p>
                    <p class="text-xs text-[var(--text-muted)] mt-1">Square PNG or ICO, up to 512 KB.</p>
                    @error('favicon')<p class="text-xs text-rose-600 mt-1">{{ $message }}</p>@enderror
                    @if ($org->favicon_path)
                        <button type="button" wire:click="remove('favicon')" wire:confirm="Remove the icon?" class="mt-1 text-xs font-semibold text-rose-600 hover:underline">Remove icon</button>
                    @endif
                </div>
            </div>

            <div>
                <label class="{{ $label }}" for="brand-privacy">Privacy policy link</label>
                <input id="brand-privacy" wire:model="privacyUrl" type="url" maxlength="500" placeholder="https://your-agency.com/privacy" class="{{ $input }}">
                <p class="text-xs text-[var(--text-muted)] mt-1">Shown under the “forgot password” and “new password” forms. Leave empty for no link.</p>
                @error('privacyUrl')<p class="text-xs text-rose-600 mt-1">{{ $message }}</p>@enderror
            </div>

            <div class="flex justify-end"><button type="submit" class="{{ $button }}" wire:loading.attr="disabled" wire:target="save,logo,favicon">Save</button></div>
        </form>
    </div>
</div>
