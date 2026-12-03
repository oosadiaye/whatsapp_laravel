@php
    $hour = (int) now(config('app.business_timezone'))->format('G');
    $greeting = $hour < 12 ? __('Good morning') : ($hour < 17 ? __('Good afternoon') : __('Good evening'));
    $firstName = \Illuminate\Support\Str::of($user->name)->before(' ')->toString();
@endphp

{{-- Home screen: one tile per module. The sidebar is hidden here (bare): the tiles ARE the navigation. --}}
<x-app-layout bare>
    <x-slot name="header">
        {{-- The sidebar (profile menu, status) is hidden on this screen, so those live up here, next to the theme toggle. --}}
        <div class="flex items-center justify-between gap-3">
            <h2 class="text-xl font-semibold leading-tight text-gray-800">{{ \App\Models\Setting::get('app_name') ?: config('app.name') }}</h2>
            <div class="flex items-center gap-1 text-sm font-normal">
                <div class="w-36"><livewire:presence-toggle :below="true" /></div>
                <a href="{{ route('profile.edit') }}" wire:navigate class="hidden rounded-lg px-3 py-2 text-gray-700 hover:bg-gray-100 sm:inline-flex">{{ __('Profile') }}</a>
                <form method="POST" action="{{ route('logout') }}">
                    @csrf
                    <button type="submit" class="rounded-lg px-3 py-2 text-red-600 hover:bg-red-50">{{ __('Sign out') }}</button>
                </form>
            </div>
        </div>
    </x-slot>

    <div class="mx-auto flex min-h-[calc(100vh-4rem)] max-w-5xl flex-col px-4 py-8 sm:px-6 lg:px-8"
         x-data="{ q: '' }"
         @keydown.window="if (event.key === '/' && !['INPUT','TEXTAREA','SELECT'].includes(document.activeElement.tagName)) { event.preventDefault(); $refs.search.focus(); }">

        <div class="text-center">
            <p class="font-display text-2xl font-semibold text-gray-900">{{ $greeting }}, {{ $firstName }}</p>
            <p class="mt-1 text-sm text-gray-500">{{ __('Pick a module to get started.') }}</p>
        </div>

        {{-- Search across module and page names. Enter opens the first match; "/" focuses the box. --}}
        <div class="mx-auto mt-6 w-full max-w-xl">
            <label for="home-search" class="sr-only">{{ __('Search modules and pages') }}</label>
            <div class="relative">
                <svg class="pointer-events-none absolute left-3.5 top-1/2 h-5 w-5 -translate-y-1/2 text-gray-500" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M21 21l-5.197-5.197m0 0A7.5 7.5 0 105.196 5.196a7.5 7.5 0 0010.607 10.607z"/></svg>
                <input id="home-search" x-ref="search" x-model="q" type="search" autocomplete="off" placeholder="{{ __('Search…  (press / )') }}"
                       @keydown.enter.prevent="[...$refs.grid.querySelectorAll('[data-tile]')].find(t => t.style.display !== 'none')?.querySelector('a')?.click()"
                       class="block w-full rounded-2xl border-gray-200 bg-white py-3 pl-11 pr-4 text-sm text-gray-900 shadow-sm focus:border-brand focus:ring-brand">
            </div>
        </div>

        <ul x-ref="grid" role="list" class="mx-auto mt-10 grid w-full grid-cols-3 gap-x-4 gap-y-8 sm:grid-cols-4 lg:grid-cols-6">
            @foreach($modules as $module)
                @php
                    $pages = $module->visiblePages($user);
                    $haystack = \Illuminate\Support\Str::lower($module->label.' '.collect($pages)->pluck('label')->implode(' '));
                    $badges = collect($pages)->pluck('badge')->filter()->unique()->values();
                @endphp
                <li data-tile data-search="{{ $haystack }}"
                    x-show="q.trim() === '' || $el.dataset.search.includes(q.trim().toLowerCase())">
                    <a href="{{ route($module->landingRoute($user)) }}" wire:navigate
                       class="group flex flex-col items-center gap-2.5 rounded-2xl p-2 focus:outline-none focus-visible:ring-2 focus-visible:ring-brand"
                       title="{{ collect($pages)->pluck('label')->implode(' · ') }}">
                        <span class="relative">
                            <span class="app-tile--{{ $module->hue }} grid h-16 w-16 place-items-center rounded-2xl text-white shadow-sm transition duration-150 group-hover:-translate-y-0.5 group-hover:shadow-md group-active:translate-y-0">
                                <x-nav-icon :paths="$module->icon" class="h-7 w-7" />
                            </span>
                            @if($badges->isNotEmpty())
                                <span class="absolute -right-2 -top-2 flex gap-1">
                                    @foreach($badges as $badge)<x-nav-badge :badge="$badge" />@endforeach
                                </span>
                            @endif
                        </span>
                        <span class="text-center text-sm font-semibold leading-tight text-gray-900">{{ $module->label }}</span>
                    </a>
                </li>
            @endforeach
        </ul>

        <p x-show="q.trim() !== '' && ![...$refs.grid.querySelectorAll('[data-tile]')].some(t => t.style.display !== 'none')" x-cloak
           class="mt-10 text-center text-sm text-gray-500">{{ __('Nothing matches that.') }}</p>
    </div>
</x-app-layout>
