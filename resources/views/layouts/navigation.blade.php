{{-- Sidebar navigation
    Shows the pages of ONE module at a time (the home screen at /home lists all modules); permission-gated per link.
    On mobile (<lg) the sidebar is a drawer triggered from the topbar hamburger;
    desktop shows it always-visible at left, 256px wide. --}}

<aside x-data="{ mobileOpen: false, isDesktop: window.matchMedia('(min-width: 1024px)').matches }"
       x-init="window.matchMedia('(min-width: 1024px)').addEventListener('change', e => isDesktop = e.matches)"
       @open-sidebar.window="mobileOpen = true"
       @keydown.escape.window="mobileOpen = false"
       class="z-30">

    {{-- Mobile backdrop --}}
    <div x-show="mobileOpen"
         x-cloak
         x-transition:enter="ease-out duration-200"
         x-transition:enter-start="opacity-0"
         x-transition:enter-end="opacity-100"
         x-transition:leave="ease-in duration-150"
         x-transition:leave-start="opacity-100"
         x-transition:leave-end="opacity-0"
         @click="mobileOpen = false"
         class="fixed inset-0 z-30 bg-gray-900/50 lg:hidden"></div>

    {{-- Sidebar drawer. When collapsed off-screen on mobile it is `inert` so
         keyboard/screen-reader users don't tab into the hidden menu; on desktop
         (isDesktop) it is always active. --}}
    <div :class="mobileOpen ? 'translate-x-0' : '-translate-x-full lg:translate-x-0'"
         x-bind:inert="!isDesktop && !mobileOpen"
         class="fixed top-0 left-0 z-40 h-screen w-64 bg-white border-r border-gray-200 shadow-sm transform transition-transform duration-200 ease-in-out lg:translate-x-0 flex flex-col">

        {{-- Brand / Logo --}}
        <div class="flex items-center gap-2 h-16 px-6 border-b border-gray-200 flex-shrink-0">
            <a href="{{ route('home') }}" class="flex items-center gap-3" aria-label="BlastIQ — all modules">
                {{-- Brand tile: a signal pulse, in the brand colour with its own legible ink. --}}
                <span class="grid place-items-center w-9 h-9 rounded-xl bg-brand text-brand-ink">
                    <svg class="w-5 h-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 12h4l2-6 4 12 2-6h6"/></svg>
                </span>
                <span class="font-display font-bold text-xl text-gray-900">BlastIQ</span>
            </a>

            {{-- Mobile close button --}}
            <button @click="mobileOpen = false" type="button" aria-label="{{ __('Close menu') }}"
                    class="ml-auto lg:hidden -m-2 p-2 text-gray-500 hover:text-gray-700 rounded-lg focus:outline-none focus-visible:ring-2 focus-visible:ring-brand">
                <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/></svg>
            </button>
        </div>

        {{-- Nav links: the pages of the module you are in (App\Support\Navigation\AppModules). On pages that belong to
             no module (profile, …) it lists the modules instead, so the sidebar is never empty. --}}
        @php
            $navUser = auth()->user();
            $navRoute = request()->route()?->getName();
            $navModule = \App\Support\Navigation\AppModules::current($navUser, $navRoute);
        @endphp
        <nav class="flex-1 overflow-y-auto px-3 py-4 space-y-4" aria-label="{{ $navModule ? $navModule->label : __('Modules') }}">
            <a href="{{ route('home') }}" wire:navigate
               class="flex items-center gap-3 px-3 py-2 rounded-lg text-sm font-semibold text-gray-600 hover:text-gray-900 hover:bg-gray-100">
                <svg class="w-5 h-5" fill="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path d="M4 4h4v4H4V4zm6 0h4v4h-4V4zm6 0h4v4h-4V4zM4 10h4v4H4v-4zm6 0h4v4h-4v-4zm6 0h4v4h-4v-4zM4 16h4v4H4v-4zm6 0h4v4h-4v-4zm6 0h4v4h-4v-4z"/></svg>
                {{ __('All modules') }}
            </a>

            @if($navModule)
                <div>
                    <h3 class="flex items-center gap-2.5 px-3 mb-2 font-display text-base font-bold text-gray-900">
                        <span class="app-tile--{{ $navModule->hue }} grid h-7 w-7 place-items-center rounded-lg text-white">
                            <x-nav-icon :paths="$navModule->icon" class="h-4 w-4" />
                        </span>
                        {{ $navModule->label }}
                    </h3>
                    <div class="space-y-1">
                        @foreach($navModule->visiblePages($navUser) as $page)
                            <x-sidebar-link :href="route($page->route)" :active="$page->isActive($navRoute)">
                                <x-nav-icon :paths="$page->icon" />
                                <span class="flex-1">{{ $page->label }}</span>
                                @if($page->badge)<x-nav-badge :badge="$page->badge" class="ml-auto" />@endif
                            </x-sidebar-link>
                        @endforeach
                    </div>
                </div>
            @else
                <div>
                    <h3 class="px-3 mb-2 text-[11px] font-bold text-gray-500 uppercase tracking-wider">{{ __('Modules') }}</h3>
                    <div class="space-y-1">
                        @foreach(\App\Support\Navigation\AppModules::visibleTo($navUser) as $module)
                            <x-sidebar-link :href="route($module->landingRoute($navUser))" :active="false">
                                <x-nav-icon :paths="$module->icon" />
                                <span class="flex-1">{{ $module->label }}</span>
                            </x-sidebar-link>
                        @endforeach
                    </div>
                </div>
            @endif
        </nav>

        {{-- Status (Available / Busy / Away): every signed-in person sets their own; it shows on the Meetings
             page. Only role=agent accounts are ever picked for incoming calls (RoundRobinAssigner), so showing
             it to other roles changes nothing about call routing. --}}
        @auth
            <div class="border-t border-gray-200 px-3 pt-3 flex-shrink-0">
                <livewire:presence-toggle />
            </div>
        @endauth

        {{-- User block at bottom --}}
        <div class="border-t border-gray-200 p-3 flex-shrink-0" x-data="{ menuOpen: false }">
            <button @click="menuOpen = !menuOpen"
                    @click.outside="menuOpen = false"
                    class="w-full flex items-center gap-3 px-3 py-2 rounded-lg hover:bg-gray-50 transition">
                <div class="flex-shrink-0 w-9 h-9 rounded-full bg-emerald-100 text-emerald-700 flex items-center justify-center text-sm font-semibold uppercase">
                    {{ Str::substr(Auth::user()->name, 0, 2) }}
                </div>
                <div class="flex-1 text-left min-w-0">
                    <p class="text-sm font-semibold text-gray-900 truncate">{{ Auth::user()->name }}</p>
                    <p class="text-xs text-gray-500 truncate">
                        @php $role = Auth::user()->roles->first()?->name ?? 'user'; @endphp
                        {{ $role }}
                    </p>
                </div>
                <svg class="w-4 h-4 text-gray-500 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"
                     :class="menuOpen ? 'rotate-180' : ''">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 15l7-7 7 7"/>
                </svg>
            </button>

            <div x-show="menuOpen" x-cloak x-transition class="mt-2 space-y-1">
                <a href="{{ route('profile.edit') }}"
                   class="flex items-center gap-2 px-3 py-2 rounded-lg text-sm text-gray-700 hover:bg-gray-50">
                    <svg class="w-4 h-4 text-gray-500" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M16 7a4 4 0 11-8 0 4 4 0 018 0zM12 14a7 7 0 00-7 7h14a7 7 0 00-7-7z"/></svg>
                    {{ __('Profile') }}
                </a>
                <form method="POST" action="{{ route('logout') }}">
                    @csrf
                    <button type="submit"
                            class="w-full flex items-center gap-2 px-3 py-2 rounded-lg text-sm text-red-600 hover:bg-red-50">
                        <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M17 16l4-4m0 0l-4-4m4 4H7m6 4v1a3 3 0 01-3 3H6a3 3 0 01-3-3V7a3 3 0 013-3h4a3 3 0 013 3v1"/></svg>
                        {{ __('Sign out') }}
                    </button>
                </form>
            </div>
        </div>
    </div>
</aside>
