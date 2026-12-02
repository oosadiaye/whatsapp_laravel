{{-- A live count pill for a navigation page (sidebar link or home tile).
     "unread" and "missed-calls" are kept fresh in the browser from #bq-realtime-data (bqBadgeWatcher, resources/js/app.js);
     the rest are server counts for this render (App\Support\Navigation\NavBadges). Hidden when the count is zero. --}}
@props(['badge'])
@php
    $pill = 'inline-flex items-center justify-center min-w-[1.25rem] h-5 px-1.5 rounded-full text-white text-xs font-semibold';
    $count = \App\Support\Navigation\NavBadges::count($badge, auth()->user());
@endphp

@if($badge === 'unread')
    <span x-data="bqBadgeWatcher('unread')" x-show="count > 0" x-text="count > 99 ? '99+' : count"
          {{ $attributes->class([$pill, 'bg-emerald-600']) }} style="display:none"></span>
@elseif($badge === 'missed-calls')
    <span x-data="bqBadgeWatcher('missed-calls')" x-show="count > 0" x-text="count > 99 ? '99+' : count"
          {{ $attributes->class([$pill, 'bg-red-600']) }} style="display:none"></span>
@elseif($badge === 'lead-attention')
    <span x-data="{ total: {{ $count }}, async refresh() { try { const r = await fetch('{{ route('lead-approvals.attention') }}', { headers: { 'Accept': 'application/json' } }); this.total = (await r.json()).total; } catch (e) {} } }"
          @lead-alert.window="refresh()" x-show="total > 0" x-text="total" data-testid="lead-attention-badge"
          style="{{ $count === 0 ? 'display:none' : '' }}"
          {{ $attributes->class([$pill, 'bg-red-600']) }}></span>
@elseif($count > 0)
    <span {{ $attributes->class([$pill, 'bg-brand']) }}
          aria-label="{{ $count }} {{ $badge === 'meetings-today' ? 'today' : 'open' }}">{{ $count }}</span>
@endif
