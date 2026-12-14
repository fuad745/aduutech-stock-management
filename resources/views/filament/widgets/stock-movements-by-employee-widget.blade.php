<x-filament-widgets::widget>
    @php $rows = $this->getEmployeeStats(); @endphp

    <x-filament::section
        heading="Stock movements by employee"
        description="All recorded movements and sales, per person."
        class="aduu-flush"
    >
        @if ($rows->isEmpty())
            <x-filament::empty-state
                class="aduu-empty"
                icon="heroicon-o-arrows-right-left"
                icon-color="gray"
                heading="No stock movements yet"
                description="Movements appear here as soon as stock is added, sold or adjusted."
            />
        @else
            @include('filament.widgets.partials.employee-movements-table', ['rows' => $rows])
        @endif
    </x-filament::section>
</x-filament-widgets::widget>
