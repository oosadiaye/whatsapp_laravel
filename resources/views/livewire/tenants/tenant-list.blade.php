@php
    $statusStyle = [
        'active' => 'bg-green-50 text-green-700',
        'trial' => 'bg-voice-soft text-voice',
        'suspended' => 'bg-amber-50 text-amber-700',
        'cancelled' => 'bg-red-50 text-red-700',
        'pending' => 'bg-gray-100 text-gray-700',
        'unknown' => 'bg-gray-100 text-gray-700',
    ];
    $totalLive = $platforms->sum('live_count');
@endphp

<div class="space-y-5">
    {{-- Per-platform counts: each chip also filters the list --}}
    <div class="flex flex-wrap items-center gap-2" role="group" aria-label="Platforms">
        <button type="button" wire:click="$set('platform', '')" aria-pressed="{{ $platform === '' ? 'true' : 'false' }}"
                class="rounded-full border px-3 py-1 text-sm {{ $platform === '' ? 'border-brand bg-brand-soft text-brand-text' : 'border-gray-200 bg-white text-gray-700 hover:bg-gray-50' }}">
            All platforms <span class="font-data text-xs">{{ number_format($totalLive) }}</span>
        </button>
        @foreach($platforms as $p)
            <button type="button" wire:click="$set('platform', '{{ $p->id }}')" aria-pressed="{{ (string) $p->id === $platform ? 'true' : 'false' }}" wire:key="chip-{{ $p->id }}"
                    class="rounded-full border px-3 py-1 text-sm {{ (string) $p->id === $platform ? 'border-brand bg-brand-soft text-brand-text' : 'border-gray-200 bg-white text-gray-700 hover:bg-gray-50' }}">
                {{ $p->name }} <span class="font-data text-xs">{{ number_format($p->live_count) }}</span>
            </button>
        @endforeach
        <a href="{{ route('tenants.platforms') }}" wire:navigate class="ml-auto text-sm font-medium text-brand-text underline">Manage platforms</a>
    </div>

    {{-- Filters --}}
    <div class="grid gap-3 rounded-2xl border border-gray-200 bg-white p-4 sm:grid-cols-2 lg:grid-cols-6">
        <div class="lg:col-span-2">
            <label for="tl-search" class="block text-xs font-bold uppercase tracking-wide text-gray-500">Search</label>
            <input id="tl-search" type="search" wire:model.live.debounce.300ms="search" maxlength="100" placeholder="Name, domain or owner" autocomplete="off"
                   class="mt-1 block w-full rounded-lg border-gray-300 text-sm shadow-sm focus:border-brand focus:ring-brand">
        </div>
        <div>
            <label for="tl-status" class="block text-xs font-bold uppercase tracking-wide text-gray-500">Status</label>
            <select id="tl-status" wire:model.live="status" class="mt-1 block w-full rounded-lg border-gray-300 text-sm shadow-sm focus:border-brand focus:ring-brand">
                <option value="">Any</option>
                @foreach($statuses as $s)<option value="{{ $s }}">{{ ucfirst($s) }}</option>@endforeach
            </select>
        </div>
        <div>
            <label for="tl-plan" class="block text-xs font-bold uppercase tracking-wide text-gray-500">Plan</label>
            <select id="tl-plan" wire:model.live="plan" class="mt-1 block w-full rounded-lg border-gray-300 text-sm shadow-sm focus:border-brand focus:ring-brand">
                <option value="">Any</option>
                @foreach($plans as $pl)<option value="{{ $pl }}">{{ $pl }}</option>@endforeach
            </select>
        </div>
        <div>
            <label for="tl-trial" class="block text-xs font-bold uppercase tracking-wide text-gray-500">Trial ends within</label>
            <select id="tl-trial" wire:model.live="trialDays" class="mt-1 block w-full rounded-lg border-gray-300 text-sm shadow-sm focus:border-brand focus:ring-brand">
                <option value="">Any time</option>
                @foreach([3, 7, 14, 30, 60] as $d)<option value="{{ $d }}">{{ $d }} days</option>@endforeach
            </select>
        </div>
        <div>
            <label for="tl-inactive" class="block text-xs font-bold uppercase tracking-wide text-gray-500">Inactive for</label>
            <select id="tl-inactive" wire:model.live="inactiveDays" class="mt-1 block w-full rounded-lg border-gray-300 text-sm shadow-sm focus:border-brand focus:ring-brand">
                <option value="">Any</option>
                @foreach([14, 30, 60, 90] as $d)<option value="{{ $d }}">{{ $d }}+ days</option>@endforeach
            </select>
        </div>
        <div class="flex items-center gap-4 sm:col-span-2 lg:col-span-6">
            <label class="inline-flex items-center gap-2 text-sm text-gray-700">
                <input type="checkbox" wire:model.live="showRemoved" class="rounded border-gray-300 text-brand focus:ring-brand"> Show tenants removed from their platform
            </label>
            @if($hasFilters)
                <button type="button" wire:click="clearFilters" class="text-sm font-medium text-brand-text underline">Clear filters</button>
            @endif
            <span class="ml-auto text-sm text-gray-500" role="status">{{ number_format($tenants->total()) }} {{ \Illuminate\Support\Str::plural('tenant', $tenants->total()) }}</span>
        </div>
    </div>

    {{-- List --}}
    @if($tenants->isEmpty())
        <div class="rounded-2xl border border-dashed border-gray-300 p-10 text-center">
            @if($platforms->isEmpty())
                <p class="font-display text-lg font-semibold text-gray-900">No platforms connected yet</p>
                <p class="mt-1 text-sm text-gray-500">Connect a platform to see its tenants here.</p>
                @if($canManage)<a href="{{ route('tenants.platforms') }}" wire:navigate class="mt-4 inline-block text-sm font-medium text-brand-text underline">Connect a platform</a>@endif
            @elseif($hasFilters)
                <p class="font-display text-lg font-semibold text-gray-900">No tenants match these filters</p>
                <button type="button" wire:click="clearFilters" class="mt-3 text-sm font-medium text-brand-text underline">Clear filters</button>
            @else
                <p class="font-display text-lg font-semibold text-gray-900">No tenants yet</p>
                <p class="mt-1 text-sm text-gray-500">Use Sync now on the Platforms page to load them.</p>
            @endif
        </div>
    @else
        {{-- Selection / messaging bar --}}
        @php
            // "All matching" counts only what will really be messaged (tenants removed from their platform are excluded).
            $selCount = $allMatching ? $selectableTotal : count($selected);
        @endphp
        @if($canWhatsapp || $canEmail)
            {{-- Pick tenants from a dropdown list (searchable, several at once) --}}
            <div class="relative max-w-md" x-data="{ open: false, q: '' }" x-on:keydown.escape="open = false" x-on:click.outside="open = false">
                <button type="button" x-on:click="open = !open" x-bind:aria-expanded="open.toString()" aria-haspopup="listbox"
                        class="flex w-full items-center justify-between rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm text-gray-800 shadow-sm hover:bg-gray-50 focus:border-brand focus:ring-brand">
                    <span>{{ $allMatching ? 'All '.number_format($selCount).' matching selected' : (count($selected) > 0 ? count($selected).' '.\Illuminate\Support\Str::plural('tenant', count($selected)).' selected' : 'Select tenants…') }}</span>
                    <svg class="h-4 w-4 text-gray-500" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M19 9l-7 7-7-7"/></svg>
                </button>
                <div x-show="open" x-cloak class="absolute z-30 mt-1 w-full rounded-xl border border-gray-200 bg-white shadow-lg">
                    <div class="border-b border-gray-100 p-2">
                        <label for="tl-pick-search" class="sr-only">Find a tenant in this list</label>
                        <input id="tl-pick-search" type="search" x-model="q" placeholder="Find a tenant…" autocomplete="off"
                               class="block w-full rounded-lg border-gray-300 text-sm focus:border-brand focus:ring-brand">
                    </div>
                    <ul class="max-h-64 overflow-y-auto py-1" role="listbox" aria-multiselectable="true" aria-label="Tenants">
                        @foreach($pickable->take(\App\Livewire\Tenants\TenantList::PICKER_LIMIT) as $p)
                            <li wire:key="pick-{{ $p->id }}" data-label="{{ strtolower($p->name.' '.$p->platform->name) }}"
                                x-show="q === '' || $el.dataset.label.includes(q.toLowerCase())">
                                <label class="flex cursor-pointer items-center gap-2 px-3 py-1.5 text-sm hover:bg-gray-50">
                                    <input type="checkbox" wire:model.live="selected" value="{{ $p->id }}" class="rounded border-gray-300 text-brand focus:ring-brand">
                                    <span class="min-w-0 flex-1 truncate text-gray-900">{{ $p->name }}</span>
                                    <span class="text-xs text-gray-500">{{ $p->platform->name }}</span>
                                </label>
                            </li>
                        @endforeach
                    </ul>
                    @if($pickable->count() > \App\Livewire\Tenants\TenantList::PICKER_LIMIT)
                        <p class="border-t border-gray-100 px-3 py-2 text-xs text-gray-500">Showing the first {{ \App\Livewire\Tenants\TenantList::PICKER_LIMIT }}. Use the filters above to narrow the list.</p>
                    @endif
                </div>
            </div>

            @if($selCount > 0)
                <div class="flex flex-wrap items-center gap-2 rounded-2xl border border-brand bg-brand-soft px-4 py-2.5" role="region" aria-label="Message the selected tenants">
                    <span class="text-sm font-medium text-gray-900" role="status">{{ number_format($selCount) }} {{ \Illuminate\Support\Str::plural('tenant', $selCount) }} selected{{ $allMatching ? ' (all matching the filters)' : '' }}</span>
                    <span class="text-sm text-gray-600">Message their owners by</span>
                    @if($canWhatsapp)
                        <button type="button" wire:click="messageSelected('whatsapp')" wire:loading.attr="disabled" wire:target="messageSelected"
                                class="rounded-lg bg-brand px-3 py-1.5 text-sm font-semibold text-brand-ink hover:bg-brand-hover disabled:opacity-60">WhatsApp</button>
                    @endif
                    @if($canEmail)
                        <button type="button" wire:click="messageSelected('email')" wire:loading.attr="disabled" wire:target="messageSelected"
                                class="rounded-lg border border-gray-300 bg-white px-3 py-1.5 text-sm text-gray-800 hover:bg-gray-50 disabled:opacity-60">Email</button>
                    @endif
                    <button type="button" wire:click="clearSelection" class="ml-auto text-sm text-gray-600 underline">Clear selection</button>
                </div>
            @else
                <div class="flex flex-wrap items-center gap-3 text-sm">
                    <button type="button" wire:click="selectPage" class="font-medium text-brand-text underline">Select this page</button>
                    @if($tenants->total() > $tenants->count())
                        <button type="button" wire:click="selectAllMatching" class="font-medium text-brand-text underline">Select all {{ number_format($tenants->total()) }} matching</button>
                    @endif
                    <span class="text-gray-500">to message the owners by WhatsApp or email.</span>
                </div>
            @endif
        @endif

        <div class="overflow-x-auto rounded-2xl border border-gray-200 bg-white">
            <table class="min-w-full divide-y divide-gray-100 text-sm">
                <thead class="bg-gray-50 text-left text-[11px] font-bold uppercase tracking-wide text-gray-500">
                    <tr>
                        @if($canWhatsapp || $canEmail)<th scope="col" class="w-10 px-4 py-2.5"><span class="sr-only">Select</span></th>@endif
                        @foreach(['name' => 'Tenant', 'status' => 'Status', 'plan' => 'Plan', 'last_active_at' => 'Last active', 'trial_ends_at' => 'Trial ends'] as $col => $label)
                            <th scope="col" class="px-4 py-2.5" aria-sort="{{ $sort === $col ? ($dir === 'asc' ? 'ascending' : 'descending') : 'none' }}">
                                <button type="button" wire:click="sortBy('{{ $col }}')" class="inline-flex items-center gap-1 uppercase tracking-wide hover:text-gray-900">
                                    {{ $label }} @if($sort === $col)<span aria-hidden="true">{{ $dir === 'asc' ? '↑' : '↓' }}</span>@endif
                                </button>
                            </th>
                        @endforeach
                        <th scope="col" class="px-4 py-2.5">Owner</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100">
                    @foreach($tenants as $t)
                        <tr wire:key="tenant-{{ $t->id }}" class="hover:bg-gray-50 {{ $t->isRemoved() ? 'opacity-60' : '' }}">
                            @if($canWhatsapp || $canEmail)
                                <td class="px-4 py-2.5">
                                    <input type="checkbox" wire:model.live="selected" value="{{ $t->id }}" @disabled($t->isRemoved() || $allMatching)
                                           aria-label="Select {{ $t->name }}" class="rounded border-gray-300 text-brand focus:ring-brand">
                                </td>
                            @endif
                            <td class="px-4 py-2.5">
                                <button type="button" wire:click="openTenant({{ $t->id }})" class="text-left focus-visible:outline focus-visible:outline-2 focus-visible:outline-brand">
                                    <span class="block font-medium text-gray-900">{{ $t->name }}</span>
                                    <span class="block text-xs text-gray-500">{{ $t->platform->name }}@if($t->domain) &middot; {{ $t->domain }}@endif</span>
                                </button>
                            </td>
                            <td class="px-4 py-2.5">
                                <span class="rounded-full px-2 py-0.5 text-xs font-medium {{ $statusStyle[$t->status] ?? $statusStyle['unknown'] }}">{{ ucfirst($t->status) }}</span>
                                @if($t->isRemoved())<span class="ml-1 rounded-full bg-gray-100 px-2 py-0.5 text-xs text-gray-700">Removed</span>@endif
                            </td>
                            <td class="px-4 py-2.5 text-gray-700">{{ $t->plan ?? '—' }}</td>
                            <td class="px-4 py-2.5 text-gray-700">{{ $t->last_active_at ? $t->last_active_at->diffForHumans() : '—' }}</td>
                            <td class="px-4 py-2.5 text-gray-700">
                                @if($t->trial_ends_at)
                                    <span class="{{ $t->trial_ends_at->isPast() ? 'text-red-700' : '' }}">{{ $t->trial_ends_at->clone()->setTimezone($tz)->format('j M Y') }}</span>
                                @else — @endif
                            </td>
                            <td class="px-4 py-2.5 text-gray-700">
                                <span class="block truncate max-w-[14rem]">{{ $t->owner_name ?? '—' }}</span>
                                <span class="block truncate max-w-[14rem] text-xs text-gray-500">{{ $t->owner_email ?? $t->owner_phone ?? 'no contact' }}</span>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>

        <div>{{ $tenants->links() }}</div>
    @endif

    {{-- ───────── Side panel ───────── --}}
    @if($open)
        <div class="fixed inset-0 z-40 flex justify-end bg-black/50" x-data x-on:keydown.escape.window="$wire.closeTenant()">
            <aside class="h-full w-full max-w-md overflow-y-auto bg-white p-5 shadow-lg" role="dialog" aria-modal="true" aria-labelledby="tenant-title" wire:key="panel-{{ $open->id }}">
                <div class="flex items-start gap-3">
                    <div class="min-w-0 flex-1">
                        <h3 id="tenant-title" class="font-display text-lg font-semibold text-gray-900">{{ $open->name }}</h3>
                        <p class="text-sm text-gray-500">{{ $open->platform->name }}@if($open->domain) &middot; {{ $open->domain }}@endif</p>
                    </div>
                    <button type="button" wire:click="closeTenant" aria-label="Close" class="rounded-lg p-1.5 text-gray-500 hover:bg-gray-100">
                        <svg class="h-5 w-5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12"/></svg>
                    </button>
                </div>

                <div class="mt-3 flex flex-wrap gap-2">
                    <span class="rounded-full px-2 py-0.5 text-xs font-medium {{ $statusStyle[$open->status] ?? $statusStyle['unknown'] }}">{{ ucfirst($open->status) }}</span>
                    @if($open->plan)<span class="rounded-full bg-gray-100 px-2 py-0.5 text-xs text-gray-700">{{ $open->plan }}</span>@endif
                    @if($open->isRemoved())<span class="rounded-full bg-red-50 px-2 py-0.5 text-xs text-red-700">Removed from the platform {{ $open->removed_remote_at->diffForHumans() }}</span>@endif
                </div>

                @if(filled($open->url) && str_starts_with($open->url, 'https://'))
                    <a href="{{ $open->url }}" target="_blank" rel="noopener noreferrer" class="mt-4 inline-block rounded-lg border border-gray-300 px-3 py-1.5 text-sm text-gray-700 hover:bg-gray-50">Open in {{ $open->platform->name }}</a>
                @endif

                <h4 class="mt-5 text-xs font-bold uppercase tracking-wide text-gray-500">Owner</h4>
                <dl class="mt-1 divide-y divide-gray-100 rounded-xl border border-gray-200 text-sm">
                    <div class="flex justify-between gap-3 px-3 py-2"><dt class="text-gray-500">Name</dt><dd class="text-right text-gray-900">{{ $open->owner_name ?? '—' }}</dd></div>
                    <div class="flex justify-between gap-3 px-3 py-2"><dt class="text-gray-500">Email</dt><dd class="break-all text-right text-gray-900">{{ $open->owner_email ?? '—' }}</dd></div>
                    <div class="flex justify-between gap-3 px-3 py-2"><dt class="text-gray-500">Phone</dt><dd class="text-right font-data text-gray-900">{{ $open->owner_phone ?? '—' }}</dd></div>
                </dl>

                <h4 class="mt-5 text-xs font-bold uppercase tracking-wide text-gray-500">Details</h4>
                <dl class="mt-1 divide-y divide-gray-100 rounded-xl border border-gray-200 text-sm">
                    <div class="flex justify-between gap-3 px-3 py-2"><dt class="text-gray-500">Signed up</dt><dd class="text-right text-gray-900">{{ $open->remote_created_at ? $open->remote_created_at->clone()->setTimezone($tz)->format('j M Y') : '—' }}</dd></div>
                    <div class="flex justify-between gap-3 px-3 py-2"><dt class="text-gray-500">Trial ends</dt><dd class="text-right text-gray-900">{{ $open->trial_ends_at ? $open->trial_ends_at->clone()->setTimezone($tz)->format('j M Y') : '—' }}</dd></div>
                    <div class="flex justify-between gap-3 px-3 py-2"><dt class="text-gray-500">Last active</dt><dd class="text-right text-gray-900">{{ $open->last_active_at ? $open->last_active_at->diffForHumans() : '—' }}</dd></div>
                    <div class="flex justify-between gap-3 px-3 py-2"><dt class="text-gray-500">Users</dt><dd class="text-right font-data text-gray-900">{{ $open->users_count ?? '—' }}</dd></div>
                    <div class="flex justify-between gap-3 px-3 py-2"><dt class="text-gray-500">Platform id</dt><dd class="text-right font-data text-gray-900">{{ $open->external_id }}</dd></div>
                </dl>

                @if(! empty($open->extra))
                    <h4 class="mt-5 text-xs font-bold uppercase tracking-wide text-gray-500">More from the platform</h4>
                    <dl class="mt-1 divide-y divide-gray-100 rounded-xl border border-gray-200 text-sm">
                        @foreach($open->extra as $key => $value)
                            <div class="flex justify-between gap-3 px-3 py-2">
                                <dt class="text-gray-500">{{ \Illuminate\Support\Str::headline((string) $key) }}</dt>
                                <dd class="break-words text-right text-gray-900">{{ is_scalar($value) ? (is_bool($value) ? ($value ? 'Yes' : 'No') : $value) : json_encode($value) }}</dd>
                            </div>
                        @endforeach
                    </dl>
                @endif

                <p class="mt-5 text-xs text-gray-500">Last synced {{ $open->synced_at ? $open->synced_at->diffForHumans() : 'never' }}.</p>
            </aside>
        </div>
    @endif
</div>
