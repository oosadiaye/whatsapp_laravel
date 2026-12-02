<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="csrf-token" content="{{ csrf_token() }}">
        {{-- Theme bootstrap. Runs before first paint: applies the saved choice, else
             the OS preference, to <html>. Toggle lives in the topbar (resources/js/theme.js). --}}
        <script nonce="{{ \Illuminate\Support\Facades\Vite::cspNonce() }}">
            (function () {
                try {
                    var saved = localStorage.getItem('bq-theme');
                    var dark = saved ? saved === 'dark' : window.matchMedia('(prefers-color-scheme: dark)').matches;
                    document.documentElement.classList.toggle('dark', dark);
                } catch (e) {}
            })();
        </script>
        {{-- Per-page <meta> tags (e.g. the task board's Echo channel id). --}}
        @stack('head')
        @auth
            <meta name="user-id" content="{{ auth()->id() }}">
            {{-- Africa's Talking WebRTC softphone registration. Minting a real
                 capability token here (cached 6h) lets the browser client come
                 ONLINE on page load, so an inbound call AT bridges to this agent
                 reaches a ready client instead of racing banner-time setup.
                 Swallows any failure so a misconfigured/unreachable voice
                 provider never blocks page render — calls just won't register. --}}
            @php
                // "Configured" = the operator has entered all three AT credentials
                // (the same signal the Settings → Voice integration panel shows as
                // "Configured ✓"). This gates whether we mint a token + load the SDK
                // at all. The status pill NO LONGER treats configured as "online" —
                // "online" now means the browser client actually registered
                // (bqVoiceClient.ready); configured only chooses the pill's
                // not-configured (red) vs not-registered-yet (amber) message.
                $bqAtVoiceConfigured = filled(\App\Models\Setting::get('africastalking_username'))
                    && filled(\App\Models\Setting::get('africastalking_virtual_number'))
                    && filled(\App\Models\Setting::getEncrypted('africastalking_api_key'));

                $bqAtVoiceToken = null;
                $bqAtClientName = null;
                if ($bqAtVoiceConfigured) {
                    // Best-effort: mint the real capability token for the browser
                    // SDK. A failure here no longer forces the pill offline — the
                    // client reboots/reconnects on its own — but is still reported.
                    try {
                        $bqAtVoiceToken = app(\App\Services\AfricasTalkingVoiceService::class)
                            ->generateClientToken(auth()->user());
                        $bqAtClientName = \App\Services\AfricasTalkingVoiceService::clientNameForUser((int) auth()->id());
                    } catch (\Throwable $e) {
                        report($e);
                    }
                }
                $bqAtVoiceReady = $bqAtVoiceConfigured;
            @endphp
            @if($bqAtVoiceToken)
                <meta name="at-voice-token" content="{{ $bqAtVoiceToken }}">
                <meta name="at-client-name" content="{{ $bqAtClientName }}">
            @endif
            <meta name="at-voice-ready" content="{{ $bqAtVoiceReady ? '1' : '0' }}">
            {{-- Call recording flag — the browser recorder only runs when this
                 is on (config/voice.php · VOICE_CALL_RECORDING_ENABLED). --}}
            <meta name="bq-recording-enabled" content="{{ \App\Support\VoiceConfig::recordingEnabled() ? '1' : '0' }}">
            {{-- WebRTC ICE servers (STUN + optional TURN) — one server-side
                 source of truth for both call paths. See App\Support\VoiceIce. --}}
            <meta name="bq-ice-servers" content="{{ json_encode(\App\Support\VoiceIce::servers(), JSON_UNESCAPED_SLASHES) }}">
        @endauth

        <title>{{ config('app.name', 'BlastIQ') }} - WhatsApp Bulk Messenger</title>

        <link rel="preconnect" href="https://fonts.bunny.net">
        {{-- Signal Desk type: Instrument Sans (body), Bricolage Grotesque (headings and
             big numbers, .font-display), JetBrains Mono (numerals/timers, .font-data).
             Same already-allowed host — no new CDN. --}}
        <link href="https://fonts.bunny.net/css?family=instrument-sans:400,500,600,700|bricolage-grotesque:600,700,800|jetbrains-mono:400,500&display=swap" rel="stylesheet" />

        @vite(['resources/css/app.css', 'resources/js/app.js'])
        {{-- Self-hosted (audit M8): no third-party CDN, so no supply-chain risk
             and CSP script-src can stay same-origin. chart.js v4.5.1 pinned. --}}
        <script src="{{ asset('vendor/chart.min.js') }}"></script>
        @auth
            @if($bqAtVoiceReady)
                {{-- ?v=<mtime> cache-buster. Everything under /vendor keeps a STABLE
                     filename behind the CDN's 4h max-age, so without this an updated
                     vendored SDK keeps serving the old bytes for hours after a deploy
                     (observed: the self-hosted-tones patch shipped but Cloudflare kept
                     returning cf-cache-status: HIT on the previous file). Vite's build
                     assets are content-hashed and never hit this. --}}
                <script defer data-at-sdk src="{{ asset('vendor/africastalking-1.0.7.js') }}?v={{ @filemtime(public_path('vendor/africastalking-1.0.7.js')) ?: '1' }}"></script>
            @endif
        @endauth
        @include('partials.pwa-head')
        @livewireStyles
    </head>
    <body class="font-sans antialiased">
        {{--
            Layout structure:
              <body>
                <aside> — sidebar (always visible on lg, drawer on mobile)
                <div class="lg:pl-64"> — content wrapper offset by sidebar width on desktop
                  <livewire:realtime-pulse /> — sticky call banner, lives INSIDE the
                                                content column so its full-width banner
                                                is offset by the sidebar on desktop
                  <header> — topbar with hamburger + page heading
                  <main> — page content
            The lg:pl-64 leaves room for the 256px-wide fixed sidebar on desktop;
            on mobile the sidebar overlays via z-index and pl-0 keeps content full-width.
        --}}

        @unless($attributes->has('bare'))
            @include('layouts.navigation')
        @endunless

        {{-- `bare` (the home screen) has no sidebar, so no offset for it either. --}}
        <div class="{{ $attributes->has('bare') ? '' : 'lg:pl-64 ' }}min-h-screen flex flex-col">

            {{-- Real-time UX layer (call banner + ringtone + notifications).
                 Mounted INSIDE the lg:pl-64 wrapper — earlier we had it at <body>
                 root, which made the sticky top banner extend full-viewport-width
                 with its left half disappearing under the sidebar on desktop. --}}
            @auth
                <livewire:realtime-pulse />
                {{-- Global in-flight outbound call banner. Mounted app-wide (not
                     just on the conversation page) so the auto-answering WebRTC
                     softphone banner exists wherever the agent is when the
                     customer answers — otherwise the <Dial> to the agent times
                     out and the call drops ("ring then abrupt end"). --}}
                @can('conversations.call')
                    <livewire:in-flight-call />
                @endcan
                {{-- Missed-call toasts (bottom-right). Reads data-missed-calls from
                     #bq-realtime-data (updated by RealtimePulse every 3s) and shows
                     a dismissable toast on delta. --}}
                @if(auth()->user()->can('conversations.call'))
                    <div x-data="bqMissedCallToast()" x-init="init()"
                         class="fixed bottom-5 right-5 z-50 flex flex-col gap-3 max-w-sm w-full pointer-events-none"
                         aria-live="polite">
                        <template x-for="(t, i) in toasts" :key="t.id">
                            <div x-show="t.visible"
                                 x-transition:enter="transition ease-out duration-300"
                                 x-transition:enter-start="opacity-0 translate-x-8"
                                 x-transition:enter-end="opacity-100 translate-x-0"
                                 x-transition:leave="transition ease-in duration-200"
                                 x-transition:leave-start="opacity-100 translate-x-0"
                                 x-transition:leave-end="opacity-0 translate-x-8"
                                 class="pointer-events-auto bg-white rounded-xl shadow-lg border border-gray-200 px-4 py-3 flex items-start gap-3">
                                <svg class="w-5 h-5 text-red-500 shrink-0 mt-0.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M15.75 6a3.75 3.75 0 11-7.5 0 3.75 3.75 0 017.5 0zM4.501 20.118a7.5 7.5 0 0114.998 0A17.933 17.933 0 0112 21.75c-2.676 0-5.216-.584-7.499-1.632z"/>
                                </svg>
                                <div class="min-w-0 flex-1">
                                    <p class="text-sm font-semibold text-gray-900">{{ __('Missed call') }}</p>
                                    <p class="text-xs text-gray-500" x-text="t.label"></p>
                                </div>
                                <button type="button" @click="dismiss(t.id)"
                                        class="shrink-0 text-gray-500 hover:text-gray-600 transition">
                                    <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12"/></svg>
                                </button>
                            </div>
                        </template>
                    </div>
                @endif
            @endauth

            {{-- Topbar — sticky, holds mobile hamburger + page heading slot --}}
            <header class="sticky top-0 z-20 bg-white/95 backdrop-blur border-b border-gray-200 h-16 flex items-center px-4 sm:px-6 lg:px-8 gap-3">
                @unless($attributes->has('bare'))
                    {{-- Mobile hamburger — fires the sidebar's open event --}}
                    <button x-data
                            @click="$dispatch('open-sidebar')"
                            class="lg:hidden p-2 -ml-2 text-gray-500 hover:text-gray-700 rounded-md hover:bg-gray-100"
                            aria-label="Open sidebar">
                        <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 6h16M4 12h16M4 18h16"/>
                        </svg>
                    </button>

                    {{-- Back to the home screen (all modules). Alt+H does the same from anywhere. --}}
                    <a href="{{ route('home') }}" wire:navigate x-data
                       @keydown.alt.h.window.prevent="Livewire.navigate('{{ route('home') }}')"
                       class="inline-flex items-center justify-center w-10 h-10 -ml-1 rounded-lg text-gray-600 hover:text-gray-900 hover:bg-gray-100 focus:outline-none focus-visible:ring-2 focus-visible:ring-brand"
                       aria-label="{{ __('All modules') }}" title="{{ __('All modules (Alt+H)') }}">
                        <svg class="w-5 h-5" fill="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path d="M4 4h4v4H4V4zm6 0h4v4h-4V4zm6 0h4v4h-4V4zM4 10h4v4H4v-4zm6 0h4v4h-4v-4zm6 0h4v4h-4v-4zM4 16h4v4H4v-4zm6 0h4v4h-4v-4zm6 0h4v4h-4v-4z"/></svg>
                    </a>
                @endunless

                {{-- Page heading slot. bq-page-title applies the Enterprise-Modern
                     display face (Bricolage Grotesque) to every page's title, app-wide. --}}
                <div class="flex-1 min-w-0 bq-page-title">
                    @isset($header)
                        {{ $header }}
                    @else
                        <h2 class="font-semibold text-xl text-gray-800 leading-tight">{{ config('app.name') }}</h2>
                    @endisset
                </div>

                {{-- Light/dark toggle. State is just the <html class="dark"> flag, persisted in
                     localStorage by bqTheme (resources/js/theme.js). --}}
                <button type="button"
                        x-data="{ dark: document.documentElement.classList.contains('dark') }"
                        @click="dark = window.bqTheme.toggle()"
                        class="inline-flex items-center justify-center w-10 h-10 rounded-lg border border-gray-200 bg-white text-gray-600 hover:text-gray-900 hover:bg-gray-50"
                        :aria-label="dark ? 'Switch to light mode' : 'Switch to dark mode'"
                        :title="dark ? 'Switch to light mode' : 'Switch to dark mode'">
                    <svg x-show="!dark" class="w-5 h-5" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" viewBox="0 0 24 24" aria-hidden="true"><path d="M20 14.5A8 8 0 019.5 4a8 8 0 1010.5 10.5z"/></svg>
                    <svg x-show="dark" x-cloak class="w-5 h-5" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" viewBox="0 0 24 24" aria-hidden="true"><path d="M12 16a4 4 0 100-8 4 4 0 000 8zM12 3v2M12 19v2M3 12h2M19 12h2M5.6 5.6L7 7M17 17l1.4 1.4M5.6 18.4L7 17M17 7l1.4-1.4"/></svg>
                </button>

                {{-- Install-app shortcut: only shows while the app can still be installed. --}}
                <button type="button" x-data="bqInstallPrompt()" x-show="available" x-cloak
                        @click="window.dispatchEvent(new CustomEvent('bq-install-open'))"
                        class="hidden sm:inline-flex items-center gap-1.5 h-10 rounded-lg border border-gray-200 bg-white px-3 text-sm font-medium text-gray-700 hover:bg-gray-50"
                        title="{{ __('Install BlastIQ as an app') }}">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3v12m0 0l-4-4m4 4l4-4M4 17v2a2 2 0 002 2h12a2 2 0 002-2v-2"/></svg>
                    {{ __('Install app') }}
                </button>

                {{-- Sound-status pill. Visible only while the AudioContext is
                     suspended (no user gesture yet OR explicit OS/browser
                     restriction). Clicking it counts as the gesture. Once
                     audio is unlocked the pill auto-hides — bqSoundIndicator
                     polls the context state every 1s. --}}
                @auth
                    <button x-data="bqSoundIndicator()" x-show="locked" x-cloak
                            @click="enable()"
                            class="hidden md:inline-flex items-center gap-1.5 rounded-full bg-amber-100 border border-amber-300 px-3 py-1 text-xs font-medium text-amber-900 hover:bg-amber-200"
                            title="Click to enable call ringtone and message notification sounds">
                        <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M5.586 15H4a1 1 0 01-1-1v-4a1 1 0 011-1h1.586l4.707-4.707C10.923 3.663 12 4.109 12 5v14c0 .891-1.077 1.337-1.707.707L5.586 15z"/>
                            <line x1="3" y1="3" x2="21" y2="21" stroke-linecap="round"/>
                        </svg>
                        Enable sound
                    </button>

                    @if(auth()->user()->can('conversations.call'))
                        {{-- Softphone status pill. "Online" = the browser client has
                             ACTUALLY registered with Africa's Talking
                             (bqVoiceClient.ready) — NOT merely that credentials are
                             configured. A registration can silently drop; showing a
                             false "online" would hide that the agent can no longer
                             receive calls. Polled every 2s so it flips the instant the
                             reconnect watchdog comes back. Two honest offline states:
                             not-configured (red) vs configured-but-not-registered
                             (amber, i.e. still coming up / reconnecting). --}}
                        <span x-data="{
                                  registered: false,
                                  configured: (document.querySelector('meta[name=at-voice-ready]')?.getAttribute('content') === '1'),
                                  refresh() {
                                      this.configured = document.querySelector('meta[name=at-voice-ready]')?.getAttribute('content') === '1';
                                      this.registered = !!(window.bqVoiceClient && window.bqVoiceClient.ready);
                                  }
                              }"
                              x-init="refresh(); setInterval(() => refresh(), 2000)"
                              :class="registered
                                  ? 'bg-brand-100 border-brand-200 text-brand-800'
                                  : (configured ? 'bg-amber-100 border-amber-300 text-amber-900' : 'bg-red-100 border-red-300 text-red-900')"
                              class="hidden md:inline-flex items-center gap-2 rounded-full border px-3 py-1 text-xs font-semibold"
                              :title="registered
                                  ? 'Softphone is registered with Africa\'s Talking — you can place and receive calls.'
                                  : (configured
                                      ? 'Softphone not registered with Africa\'s Talking yet — reconnecting. You will not receive calls until it is online; reload the page if this persists.'
                                      : 'Africa\'s Talking voice is not configured — add the username, API key, and virtual number under Settings → Voice Provider.')">
                            <span class="w-2 h-2 rounded-full"
                                  :class="registered ? 'bg-brand shadow-[0_0_0_3px_rgb(var(--brand)/0.22)]' : (configured ? 'bg-amber-500 animate-pulse' : 'bg-red-500')"></span>
                            <span x-text="registered ? 'Voice ready' : (configured ? 'Voice reconnecting…' : 'Voice offline')"></span>
                        </span>
                    @endif
                @endauth
            </header>

            {{-- Flash messages — pinned just below topbar --}}
            @if(session('success') || session('error') || session('warning') || session('info'))
                <div class="px-4 sm:px-6 lg:px-8 pt-4">
                    @if(session('success'))
                        <div class="rounded-lg bg-green-50 border border-green-200 px-4 py-3 text-sm text-green-800 flex items-start gap-2"
                             x-data="{show:true}" x-show="show" x-cloak>
                            <svg class="w-5 h-5 flex-shrink-0 text-green-600" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"/></svg>
                            <span class="flex-1">{{ session('success') }}</span>
                            <button @click="show=false" class="text-green-600 hover:text-green-800">&times;</button>
                        </div>
                    @endif
                    @if(session('info'))
                        <div class="rounded-lg bg-blue-50 border border-blue-200 px-4 py-3 text-sm text-blue-800 flex items-start gap-2"
                             x-data="{show:true}" x-show="show" x-cloak>
                            <svg class="w-5 h-5 flex-shrink-0 text-blue-600" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                            <span class="flex-1">{{ session('info') }}</span>
                            <button @click="show=false" class="text-blue-600 hover:text-blue-800">&times;</button>
                        </div>
                    @endif
                    @if(session('warning'))
                        <div class="rounded-lg bg-yellow-50 border border-yellow-200 px-4 py-3 text-sm text-yellow-800 flex items-start gap-2"
                             x-data="{show:true}" x-show="show" x-cloak>
                            <svg class="w-5 h-5 flex-shrink-0 text-yellow-600" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01M5 19h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v10a2 2 0 002 2z"/></svg>
                            <span class="flex-1">{{ session('warning') }}</span>
                            <button @click="show=false" class="text-yellow-600 hover:text-yellow-800">&times;</button>
                        </div>
                    @endif
                    @if(session('error'))
                        <div class="rounded-lg bg-red-50 border border-red-200 px-4 py-3 text-sm text-red-800 flex items-start gap-2"
                             x-data="{show:true}" x-show="show" x-cloak>
                            <svg class="w-5 h-5 flex-shrink-0 text-red-600" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/></svg>
                            <span class="flex-1">{{ session('error') }}</span>
                            <button @click="show=false" class="text-red-600 hover:text-red-800">&times;</button>
                        </div>
                    @endif
                </div>
            @endif

            {{-- Page content fills remaining vertical space --}}
            <main class="flex-1">
                {{ $slot }}
            </main>
        </div>

        {{-- Delegated confirm() guard for destructive forms. Replaces per-form
             onsubmit="return confirm(...)" handlers, which a nonce-based CSP
             can't allow (nonces don't cover inline event-handler attributes).
             Capture-phase delegation also covers Livewire-rendered forms. --}}
        <script nonce="{{ \Illuminate\Support\Facades\Vite::cspNonce() }}">
            document.addEventListener('submit', function (e) {
                var form = e.target;
                if (form instanceof HTMLFormElement && form.dataset.confirm && !window.confirm(form.dataset.confirm)) {
                    e.preventDefault();
                    e.stopPropagation();
                }
            }, true);
        </script>

        @auth
            {{-- Toasts for the `notify` event Livewire components dispatch (resources/js/notify.js). Top-right, under the bar, so they never cover the mail composer. --}}
            <div x-data="bqNotify()" @notify.window="push($event.detail)"
                 class="pointer-events-none fixed right-4 top-20 z-50 flex w-[calc(100vw-2rem)] max-w-sm flex-col gap-2"
                 role="status" aria-live="polite" data-testid="notify-toasts">
                <template x-for="t in toasts" :key="t.id">
                    <div class="pointer-events-auto flex items-start gap-2 rounded-xl border border-gray-200 border-l-4 bg-white p-3 text-sm shadow-lg"
                         :class="t.type === 'error' ? 'border-l-red-600 text-red-800' : 'border-l-emerald-600 text-gray-800'">
                        <span class="flex-1" x-text="t.text"></span>
                        <button type="button" class="text-gray-500 hover:text-gray-800" @click="dismiss(t.id)" aria-label="Dismiss">&times;</button>
                    </div>
                </template>
            </div>

            @can('leads.manage')
                {{-- Live alerts: a prospect replied, or an AI decision needs you. Fed by the lead.alert broadcast (resources/js/app.js). --}}
                <div x-data="{ toasts: [], push(d) { const id = Date.now() + Math.random(); this.toasts.push({ id: id, headline: d.headline, company: d.company, url: d.url, kind: d.kind }); setTimeout(() => { this.toasts = this.toasts.filter(t => t.id !== id); }, 15000); } }"
                     @lead-alert.window="push($event.detail)"
                     class="pointer-events-none fixed bottom-4 right-4 z-50 flex w-[calc(100vw-2rem)] max-w-sm flex-col gap-2"
                     role="status" aria-live="polite" data-testid="lead-toasts">
                    <template x-for="t in toasts" :key="t.id">
                        <div class="pointer-events-auto rounded-xl border border-gray-200 bg-white p-4 shadow-lg" :class="t.kind === 'needs_attention' ? 'border-l-4 border-l-red-600' : 'border-l-4 border-l-emerald-600'">
                            <p class="text-sm font-semibold text-gray-900" x-text="t.headline"></p>
                            <p class="mt-0.5 text-xs text-gray-500" x-show="t.company" x-text="t.company"></p>
                            <div class="mt-2 flex items-center gap-3">
                                <a :href="t.url" class="text-sm font-medium text-brand-text hover:underline">Open lead</a>
                                <button type="button" class="text-xs text-gray-500 hover:text-gray-800" @click="toasts = toasts.filter(x => x.id !== t.id)">Dismiss</button>
                            </div>
                        </div>
                    </template>
                </div>
            @endcan
        @endauth

        @livewireScripts
        @stack('scripts')
        @include('partials.pwa-install-modal')
    </body>
</html>
