<x-app-layout>
    <x-slot name="header">
        <div class="flex items-center justify-between gap-3 flex-wrap">
            <h2 class="text-xl font-semibold leading-tight text-gray-800">{{ __('Team task report') }}</h2>
            <a href="{{ route('tasks.report.export', array_filter($filters, fn ($v) => filled($v))) }}"
               class="text-sm font-medium text-brand-text underline">{{ __('Download CSV') }}</a>
        </div>
    </x-slot>

    <div class="py-6 max-w-7xl mx-auto sm:px-6 lg:px-8">
        {{-- A plain GET form: a filtered report can be bookmarked or shared. --}}
        <form method="GET" action="{{ route('tasks.report') }}" class="mb-4 grid gap-3 rounded-xl border border-gray-200 bg-white p-4 sm:grid-cols-2 lg:grid-cols-5" role="search" aria-label="{{ __('Filter the report') }}">
            <div class="lg:col-span-2">
                <label for="tr-board" class="block text-xs font-bold uppercase tracking-wide text-gray-500">{{ __('Board') }}</label>
                <select id="tr-board" name="board" class="mt-1 block w-full rounded-lg border-gray-300 text-sm shadow-sm focus:border-brand focus:ring-brand">
                    <option value="">{{ __('All boards') }}</option>
                    @foreach($boards as $b)
                        <option value="{{ $b->id }}" @selected((int) ($filters['board'] ?? 0) === $b->id)>{{ $b->name }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label for="tr-from" class="block text-xs font-bold uppercase tracking-wide text-gray-500">{{ __('Created from') }}</label>
                <input id="tr-from" type="date" name="from" value="{{ $filters['from'] ?? '' }}"
                       class="mt-1 block w-full rounded-lg border-gray-300 text-sm shadow-sm focus:border-brand focus:ring-brand">
            </div>
            <div>
                <label for="tr-to" class="block text-xs font-bold uppercase tracking-wide text-gray-500">{{ __('Created to') }}</label>
                <input id="tr-to" type="date" name="to" value="{{ $filters['to'] ?? '' }}"
                       class="mt-1 block w-full rounded-lg border-gray-300 text-sm shadow-sm focus:border-brand focus:ring-brand">
            </div>
            <div class="flex items-end gap-3">
                <button type="submit" class="rounded-lg bg-brand px-4 py-2 text-sm font-semibold text-brand-ink hover:bg-brand-hover">{{ __('Filter') }}</button>
                @if($hasFilters)
                    <a href="{{ route('tasks.report') }}" class="text-sm font-medium text-brand-text underline">{{ __('Clear') }}</a>
                @endif
            </div>
            <p class="text-sm text-gray-500 sm:col-span-2 lg:col-span-5">
                {{ __('A card with several people on it counts for each of them, so the rows can add up to more than the number of cards. Cards on archived boards are left out.') }}
            </p>
        </form>

        <div class="bg-white border border-gray-200 rounded-xl shadow-sm overflow-x-auto">
            <table class="w-full text-sm">
                <thead>
                    <tr class="border-b border-gray-200 text-left text-xs uppercase tracking-wide text-gray-500">
                        <th scope="col" class="px-4 py-3 font-medium">{{ __('Person') }}</th>
                        @foreach($columns as $column)
                            <th scope="col" class="px-3 py-3 text-right font-medium whitespace-nowrap">
                                <span class="inline-block w-2 h-2 rounded-full mr-1 align-middle" style="background: {{ $column['color'] }}"></span>{{ $column['name'] }}
                            </th>
                        @endforeach
                        @if($hasOther)
                            <th scope="col" class="px-3 py-3 text-right font-medium">{{ __('Other') }}</th>
                        @endif
                        <th scope="col" class="px-3 py-3 text-right font-medium">{{ __('Open') }}</th>
                        <th scope="col" class="px-3 py-3 text-right font-medium">{{ __('Overdue') }}</th>
                        <th scope="col" class="px-4 py-3 text-right font-medium">{{ __('Total') }}</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100">
                    @forelse($rows as $row)
                        <tr>
                            <th scope="row" class="px-4 py-3 text-left font-semibold text-gray-900">
                                {{ $row['name'] }}
                                @unless($row['user'])
                                    <span class="ml-1 text-xs font-normal text-amber-700">{{ __('nobody is on these') }}</span>
                                @endunless
                            </th>
                            @foreach($columns as $slug => $column)
                                @php $n = $row['counts'][$slug] ?? 0; @endphp
                                <td class="px-3 py-3 text-right {{ $n > 0 ? 'text-gray-900' : 'text-gray-300' }}">{{ $n }}</td>
                            @endforeach
                            @if($hasOther)
                                <td class="px-3 py-3 text-right text-gray-500">{{ $row['counts']['other'] ?? 0 }}</td>
                            @endif
                            <td class="px-3 py-3 text-right font-semibold text-gray-900">{{ $row['open'] }}</td>
                            <td class="px-3 py-3 text-right">
                                @if($row['overdue'] > 0)
                                    <span class="font-semibold text-red-600">{{ $row['overdue'] }}</span>
                                @else
                                    <span class="text-gray-300">0</span>
                                @endif
                            </td>
                            <td class="px-4 py-3 text-right text-gray-500">{{ $row['total'] }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="{{ count($columns) + 4 + ($hasOther ? 1 : 0) }}" class="px-4 py-12 text-center text-sm text-gray-500">
                                {{ $hasFilters ? __('No cards match these filters.') : __('No cards yet.') }}
                                @if($hasFilters)
                                    <a href="{{ route('tasks.report') }}" class="text-brand-text font-semibold underline">{{ __('Clear filters') }}</a>
                                @endif
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
</x-app-layout>
