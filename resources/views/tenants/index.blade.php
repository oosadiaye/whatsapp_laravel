<x-app-layout>
    <x-slot name="header">
        <h2 class="text-xl font-semibold leading-tight text-gray-800">Tenants</h2>
    </x-slot>

    <div class="py-6 max-w-7xl mx-auto px-4 lg:px-8">
        <livewire:tenants.tenant-list />
    </div>
</x-app-layout>
