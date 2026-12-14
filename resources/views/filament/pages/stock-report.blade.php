<x-filament-panels::page>
    @php
        $summary = $this->getSummary();
        $rows = $this->getEmployeeStats();
        $hasMovements = $summary['total_movements'] > 0;
    @endphp

    <x-filament::section heading="Date range" :description="$this->getRangeDescription()">
        <div class="aduu-form-row">
            <div class="aduu-field">
                <label class="aduu-label" for="stock-report-date-from">From</label>
                <x-filament::input.wrapper>
                    <x-filament::input
                        type="date"
                        id="stock-report-date-from"
                        wire:model.live="dateFrom"
                        :max="$dateTo"
                    />
                </x-filament::input.wrapper>
            </div>

            <div class="aduu-field">
                <label class="aduu-label" for="stock-report-date-to">To</label>
                <x-filament::input.wrapper>
                    <x-filament::input
                        type="date"
                        id="stock-report-date-to"
                        wire:model.live="dateTo"
                        :min="$dateFrom"
                    />
                </x-filament::input.wrapper>
            </div>
        </div>
    </x-filament::section>

    @if ($hasMovements)
        <div class="aduu-stat-grid">
            <div class="aduu-stat">
                <span class="aduu-stat-label">Movements</span>
                <span class="aduu-stat-value">{{ number_format($summary['total_movements']) }}</span>
            </div>

            <div class="aduu-stat">
                <span class="aduu-stat-label">Units added</span>
                <span class="aduu-stat-value">{{ number_format($summary['total_added']) }}</span>
            </div>

            <div class="aduu-stat">
                <span class="aduu-stat-label">Units removed</span>
                <span class="aduu-stat-value">{{ number_format($summary['total_removed']) }}</span>
                <span class="aduu-stat-description">Sales and other removals</span>
            </div>

            <div class="aduu-stat">
                <span class="aduu-stat-label">Sales</span>
                <span class="aduu-stat-value">{{ number_format($summary['sales_revenue'], 2) }} ETB</span>
            </div>
        </div>

        <x-filament::section heading="Movements by employee" class="aduu-flush">
            @include('filament.widgets.partials.employee-movements-table', ['rows' => $rows])
        </x-filament::section>
    @else
        <x-filament::section>
            <x-filament::empty-state
                class="aduu-empty"
                icon="heroicon-o-chart-bar"
                icon-color="gray"
                heading="No movements in this date range"
                description="Nothing was added, sold or adjusted between these dates. Try a wider range."
            />
        </x-filament::section>
    @endif
</x-filament-panels::page>
