<x-layouts::app.sidebar :title="$title ?? null">
    <flux:main container class="max-w-6xl">
        {{ $slot }}
    </flux:main>
</x-layouts::app.sidebar>
