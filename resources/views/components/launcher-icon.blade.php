{{-- The "all modules" grid: nine dots, each in one of the module tile colours (tokens in resources/css/app.css). --}}
@php
    $dots = ['green', 'blue', 'violet', 'orange', 'rose', 'amber', 'cyan', 'pink', 'teal'];
@endphp
<svg {{ $attributes->merge(['class' => 'w-5 h-5']) }} viewBox="0 0 24 24" aria-hidden="true">
    @foreach($dots as $i => $hue)
        <rect x="{{ 2 + ($i % 3) * 7.5 }}" y="{{ 2 + intdiv($i, 3) * 7.5 }}" width="6" height="6" rx="1.8" style="fill: rgb(var(--app-{{ $hue }}))"/>
    @endforeach
</svg>
