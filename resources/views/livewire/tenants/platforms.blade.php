<div class="space-y-5" wire:poll.8s.visible>{{-- a queued sync finishes in the background: refresh the numbers while the page is open --}}
    <div class="flex flex-wrap items-start justify-between gap-3">
        <p class="max-w-2xl text-sm text-gray-600">
            Each platform serves a small standard feed of its tenants; BlastIQ reads it on a schedule and keeps its own copy, so this list keeps working
            even when a platform is down. The integration kit (<span class="font-data">docs/PLATFORM-FEED.md</span>) has ready-to-paste code for Laravel and Node apps.
        </p>
        <div class="flex items-center gap-2">
            <a href="{{ route('tenants.index') }}" wire:navigate class="rounded-lg border border-gray-300 px-3 py-2 text-sm text-gray-700 hover:bg-gray-50">All tenants</a>
            @if($canManage)
                <button type="button" wire:click="openForm"
                        class="rounded-lg bg-brand px-4 py-2 text-sm font-semibold text-brand-ink hover:bg-brand-hover focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand">
                    Connect a platform
                </button>
            @endif
        </div>
    </div>

    @forelse($platforms as $platform)
        <section class="rounded-2xl border border-gray-200 bg-white p-5" aria-labelledby="platform-{{ $platform->id }}" wire:key="platform-{{ $platform->id }}">
            <div class="flex flex-wrap items-start gap-3">
                <div class="min-w-0 flex-1">
                    <div class="flex flex-wrap items-center gap-2">
                        <h3 id="platform-{{ $platform->id }}" class="font-display text-base font-semibold text-gray-900">{{ $platform->name }}</h3>
                        @if(! $platform->is_active)
                            <span class="rounded-full bg-gray-100 px-2 py-0.5 text-xs text-gray-700">Paused</span>
                        @elseif($platform->last_error)
                            <span class="rounded-full bg-red-50 px-2 py-0.5 text-xs font-medium text-red-700">Needs attention</span>
                        @elseif($platform->last_synced_at)
                            <span class="rounded-full bg-green-50 px-2 py-0.5 text-xs font-medium text-green-700">Connected</span>
                        @else
                            <span class="rounded-full bg-amber-50 px-2 py-0.5 text-xs font-medium text-amber-700">Not synced yet</span>
                        @endif
                        @if($platform->sync_contacts)
                            <span class="rounded-full bg-voice-soft px-2 py-0.5 text-xs text-voice">Owners synced to Contacts</span>
                        @endif
                    </div>
                    <p class="mt-0.5 truncate font-data text-xs text-gray-500" title="{{ $platform->base_url }}">{{ $platform->base_url }}</p>
                    <p class="mt-1 text-xs text-gray-500">
                        <span class="font-data">{{ number_format($platform->tenant_count) }}</span> {{ \Illuminate\Support\Str::plural('tenant', $platform->tenant_count) }}
                        &middot; every {{ $platform->sync_interval_minutes }} min
                        &middot; last synced {{ $platform->last_synced_at ? $platform->last_synced_at->diffForHumans() : 'never' }}
                        @if($platform->platform_version) &middot; feed v{{ $platform->platform_version }} @endif
                        &middot; connected by {{ $platform->owner?->name ?? 'a former colleague' }}
                    </p>
                </div>

                @if($canManage)
                    <div class="flex flex-wrap items-center gap-2">
                        <button type="button" wire:click="testConnection({{ $platform->id }})" wire:loading.attr="disabled" wire:target="testConnection({{ $platform->id }})"
                                class="rounded-lg border border-gray-300 px-3 py-1.5 text-sm text-gray-700 hover:bg-gray-50 disabled:opacity-60">Test connection</button>
                        <button type="button" wire:click="syncNow({{ $platform->id }})" wire:loading.attr="disabled" wire:target="syncNow({{ $platform->id }})"
                                class="rounded-lg border border-gray-300 px-3 py-1.5 text-sm text-gray-700 hover:bg-gray-50 disabled:opacity-60">Sync now</button>
                        <button type="button" wire:click="openForm({{ $platform->id }})" class="rounded-lg border border-gray-300 px-3 py-1.5 text-sm text-gray-700 hover:bg-gray-50">Edit</button>
                        <button type="button" wire:click="toggleActive({{ $platform->id }})" class="rounded-lg border border-gray-300 px-3 py-1.5 text-sm text-gray-700 hover:bg-gray-50">
                            {{ $platform->is_active ? 'Pause' : 'Resume' }}
                        </button>
                        <button type="button" wire:click="disconnect({{ $platform->id }})"
                                wire:confirm="Disconnect {{ $platform->name }}? Its tenants will be removed from this list (nothing changes on the platform itself)."
                                class="rounded-lg border border-red-300 px-3 py-1.5 text-sm text-red-700 hover:bg-red-50">Disconnect</button>
                    </div>
                @endif
            </div>

            <div wire:loading wire:target="testConnection({{ $platform->id }}), syncNow({{ $platform->id }})" class="mt-3 text-sm text-gray-500" role="status">Talking to the platform…</div>

            @if(isset($results[$platform->id]))
                <p class="mt-3 rounded-lg px-3 py-2 text-sm {{ $results[$platform->id]['ok'] ? 'bg-green-50 text-green-700' : 'bg-red-50 text-red-700' }}" role="status">
                    {{ $results[$platform->id]['message'] }}
                </p>
            @elseif($platform->last_error)
                <p class="mt-3 rounded-lg bg-red-50 px-3 py-2 text-sm text-red-700" role="alert">{{ $platform->last_error }}</p>
            @endif
        </section>
    @empty
        <div class="rounded-2xl border border-dashed border-gray-300 p-10 text-center">
            <p class="font-display text-lg font-semibold text-gray-900">No platforms connected yet</p>
            <p class="mt-1 text-sm text-gray-500">Connect your first platform to see its tenants here.</p>
        </div>
    @endforelse

    {{-- ───────── Connect / edit ───────── --}}
    @if($showForm)
        <div class="fixed inset-0 z-50 flex items-end justify-center bg-black/50 sm:items-center sm:p-4" x-data x-on:keydown.escape.window="$wire.closeForm()">
            <form wire:submit="save" class="max-h-[92vh] w-full overflow-y-auto rounded-t-2xl bg-white p-5 shadow-lg sm:max-w-lg sm:rounded-2xl"
                  role="dialog" aria-modal="true" aria-labelledby="platform-form-title">
                <div class="flex items-center justify-between">
                    <h3 id="platform-form-title" class="font-display text-lg font-semibold text-gray-900">{{ $editingId ? 'Edit platform' : 'Connect a platform' }}</h3>
                    <button type="button" wire:click="closeForm" aria-label="Close" class="rounded-lg p-1.5 text-gray-500 hover:bg-gray-100">
                        <svg class="h-5 w-5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12"/></svg>
                    </button>
                </div>

                <div class="mt-4 space-y-4">
                    <div>
                        <label for="pf-name" class="block text-sm font-medium text-gray-700">Name</label>
                        <input id="pf-name" type="text" wire:model="name" maxlength="120" placeholder="Estate Manager" autofocus
                               class="mt-1 block w-full rounded-lg border-gray-300 text-sm shadow-sm focus:border-brand focus:ring-brand">
                        @error('name') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
                    </div>

                    <div>
                        <label for="pf-url" class="block text-sm font-medium text-gray-700">Platform address</label>
                        <input id="pf-url" type="url" wire:model="baseUrl" maxlength="255" placeholder="https://estate.yourdomain.com" autocomplete="off" spellcheck="false"
                               class="mt-1 block w-full rounded-lg border-gray-300 font-data text-sm shadow-sm focus:border-brand focus:ring-brand">
                        @error('baseUrl') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
                        <p class="mt-1 text-xs text-gray-500">The platform's own address (not its website's marketing page). BlastIQ adds <span class="font-data">/api/blastiq/v1/tenants</span>. Must be https and public.</p>
                    </div>

                    <div>
                        <label for="pf-token" class="block text-sm font-medium text-gray-700">Access token</label>
                        <input id="pf-token" type="password" wire:model="token" maxlength="512" autocomplete="new-password" spellcheck="false"
                               placeholder="{{ $editingId ? '•••••••• (saved — leave blank to keep)' : 'The secret from the platform' }}"
                               class="mt-1 block w-full rounded-lg border-gray-300 font-data text-sm shadow-sm focus:border-brand focus:ring-brand">
                        @error('token') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
                        <p class="mt-1 text-xs text-gray-500">Stored encrypted and never shown again. If you change the address you must enter it again.</p>
                    </div>

                    <div>
                        <label for="pf-interval" class="block text-sm font-medium text-gray-700">Check for changes every</label>
                        <select id="pf-interval" wire:model="interval" class="mt-1 block w-full rounded-lg border-gray-300 text-sm shadow-sm focus:border-brand focus:ring-brand sm:w-48">
                            @foreach($intervals as $minutes)
                                <option value="{{ $minutes }}">{{ $minutes }} minutes</option>
                            @endforeach
                        </select>
                        @error('interval') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
                    </div>

                    <label class="flex items-start gap-2 rounded-lg border border-gray-200 bg-gray-50 px-3 py-2.5 text-sm text-gray-800">
                        <input type="checkbox" wire:model="syncContacts" class="mt-0.5 rounded border-gray-300 text-brand focus:ring-brand">
                        <span>
                            <span class="font-medium">Keep tenant owners in my Contacts</span>
                            <span class="block text-xs text-gray-500">Owners become Contacts in groups per platform and status, ready for WhatsApp and email campaigns.</span>
                        </span>
                    </label>
                </div>

                <div class="mt-6 flex justify-end gap-2">
                    <button type="button" wire:click="closeForm" class="rounded-lg border border-gray-300 px-4 py-2 text-sm text-gray-700 hover:bg-gray-50">Cancel</button>
                    <button type="submit" wire:loading.attr="disabled" wire:target="save"
                            class="rounded-lg bg-brand px-4 py-2 text-sm font-semibold text-brand-ink hover:bg-brand-hover disabled:opacity-60 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand">
                        {{ $editingId ? 'Save changes' : 'Connect' }}
                    </button>
                </div>
            </form>
        </div>
    @endif
</div>
