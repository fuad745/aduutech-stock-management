<x-filament-panels::page>
    <x-filament::section
        heading="Find a lot"
        description="Enter a lot number to see which customers received stock from it, and how much."
    >
        <div class="aduu-stack-sm">
            {{-- Enter in the field submits the form. --}}
            <form wire:submit="search" class="aduu-inline-form">
                <div class="aduu-field">
                    <label class="aduu-label" for="recall-lot-number">Lot number</label>
                    <x-filament::input.wrapper
                        prefix-icon="heroicon-m-magnifying-glass"
                        :valid="! $errors->has('lotNumber')"
                    >
                        <x-filament::input
                            type="search"
                            id="recall-lot-number"
                            wire:model="lotNumber"
                            placeholder="e.g. LOT-2025-001"
                            maxlength="255"
                            autocomplete="off"
                            autocapitalize="characters"
                            enterkeyhint="search"
                        />
                    </x-filament::input.wrapper>
                </div>

                <x-filament::button type="submit" wire:target="search">
                    Search
                </x-filament::button>
            </form>

            @error('lotNumber')
                <p class="aduu-error">{{ $message }}</p>
            @enderror
        </div>
    </x-filament::section>

    @if ($searched)
        @php $results = $this->getResults(); @endphp

        @if ($results->isEmpty())
            <x-filament::section>
                <x-filament::empty-state
                    class="aduu-empty"
                    icon="heroicon-o-magnifying-glass"
                    icon-color="gray"
                    :heading="'No lot found for “' . $lotNumber . '”'"
                    description="Check the number against the label: it must match the lot number exactly as it was entered under Batches. Archived lots are included in the search."
                />
            </x-filament::section>
        @else
            @if ($results->count() > 1)
                <p class="aduu-hint">
                    {{ $results->count() }} products have a lot with this number. Each one is listed separately below.
                    @if ($results->count() >= \App\Filament\Pages\RecallQuery::MAX_LOTS)
                        Only the first {{ \App\Filament\Pages\RecallQuery::MAX_LOTS }} are shown.
                    @endif
                </p>
            @endif

            @foreach ($results as $result)
                @php
                    $batch = $result['batch'];
                    $product = $result['product'];
                    $recipients = $result['recipients'];
                    $movements = $result['movements'];
                    $hasDispatches = $result['movement_count'] > 0;
                    $unnamed = (int) $recipients->filter(fn ($r) => $r['customer'] === null)->sum('quantity');
                @endphp

                <x-filament::section class="aduu-flush" wire:key="recall-lot-{{ $batch->id }}">
                    <x-slot name="heading">
                        {{ $product?->product_name ?? 'Deleted product' }}
                    </x-slot>

                    <x-slot name="description">
                        Lot {{ $batch->lot_number }}
                        @if (filled($product?->brand))
                            · {{ $product->brand }}
                        @endif
                    </x-slot>

                    @if ($result['is_expired'] || $result['is_archived'] || $product?->trashed())
                        <x-slot name="afterHeader">
                            <div class="aduu-actions">
                                @if ($result['is_expired'])
                                    <x-filament::badge color="danger">Expired</x-filament::badge>
                                @endif
                                @if ($result['is_archived'])
                                    <x-filament::badge color="gray">Lot archived</x-filament::badge>
                                @endif
                                @if ($product?->trashed())
                                    <x-filament::badge color="gray">Product archived</x-filament::badge>
                                @endif
                            </div>
                        </x-slot>
                    @endif

                    <div class="aduu-pad">
                        <dl class="aduu-facts">
                            <div class="aduu-fact">
                                <dt>Units dispatched</dt>
                                <dd>{{ number_format($result['total_dispatched']) }}</dd>
                            </div>
                            <div class="aduu-fact">
                                <dt>Recipients</dt>
                                <dd>{{ number_format($recipients->count()) }}</dd>
                            </div>
                            <div class="aduu-fact">
                                <dt>Still in stock</dt>
                                <dd>{{ number_format($result['quantity_remaining']) }}</dd>
                            </div>
                            <div class="aduu-fact">
                                <dt>Expiry date</dt>
                                <dd>{{ $batch->expiry_date?->format('M j, Y') ?? 'None' }}</dd>
                            </div>
                        </dl>
                    </div>

                    @if (! $hasDispatches)
                        <div class="aduu-divider-top">
                            <x-filament::empty-state
                                class="aduu-empty"
                                icon="heroicon-o-check-circle"
                                icon-color="gray"
                                heading="Nothing dispatched from this lot"
                                :description="'No sale or stock-out has been recorded against this lot. ' . number_format($result['quantity_remaining']) . ' still in stock.'"
                            />
                        </div>
                    @else
                        {{-- Who received it, and how much: the first thing a recall needs. --}}
                        <div class="aduu-pad aduu-divider-top aduu-stack-xs">
                            <h3 class="aduu-subheading">Who received it</h3>
                            @if ($unnamed > 0)
                                <p class="aduu-hint">
                                    {{ number_format($unnamed) }} {{ $unnamed === 1 ? 'unit was' : 'units were' }}
                                    dispatched without a customer on record. See the dispatch records below for who recorded them.
                                </p>
                            @endif
                        </div>

                        <div class="aduu-table-wrap" tabindex="0" role="region" aria-label="Recipients of lot {{ $batch->lot_number }}">
                            <table class="aduu-table">
                                <thead>
                                    <tr>
                                        <th scope="col">Customer</th>
                                        <th scope="col" class="aduu-num">Units</th>
                                        <th scope="col" class="aduu-num">Dispatches</th>
                                        <th scope="col">Last dispatched</th>
                                        <th scope="col">Contact</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach ($recipients as $recipient)
                                        @php $customer = $recipient['customer']; @endphp
                                        <tr>
                                            <td class="aduu-wrap">
                                                @if (! $customer)
                                                    <span class="aduu-muted">No customer recorded</span>
                                                @elseif ($customer->trashed())
                                                    {{ $customer->name }}
                                                    <x-filament::badge color="gray" size="sm" class="aduu-inline-badge">Archived</x-filament::badge>
                                                @else
                                                    <x-filament::link :href="\App\Filament\Resources\Customers\CustomerResource::getUrl('view', ['record' => $customer])">
                                                        {{ $customer->name }}
                                                    </x-filament::link>
                                                @endif
                                            </td>
                                            <td class="aduu-num aduu-strong">{{ number_format($recipient['quantity']) }}</td>
                                            <td class="aduu-num">{{ number_format($recipient['movement_count']) }}</td>
                                            <td>{{ \App\Filament\Support\PhoneDetail::dateTime($recipient['last_dispatched_at'], 'M j, Y') ?? '—' }}</td>
                                            <td class="aduu-muted">
                                                {{ collect([$customer?->contact_person, $customer?->phone, $customer?->city])->filter()->implode(' · ') ?: '—' }}
                                            </td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>

                        <div class="aduu-pad aduu-divider-top aduu-stack-xs">
                            <h3 class="aduu-subheading">Dispatch records</h3>
                            <p class="aduu-hint">
                                @if ($result['has_more'])
                                    Showing the latest {{ number_format($movements->count()) }} of {{ number_format($result['movement_count']) }}.
                                @else
                                    {{ number_format($result['movement_count']) }} {{ $result['movement_count'] === 1 ? 'record' : 'records' }}, newest first.
                                @endif
                            </p>
                        </div>

                        <div class="aduu-table-wrap" tabindex="0" role="region" aria-label="Dispatch records for lot {{ $batch->lot_number }}">
                            <table class="aduu-table">
                                <thead>
                                    <tr>
                                        <th scope="col">Date</th>
                                        <th scope="col">Customer</th>
                                        <th scope="col" class="aduu-num">Units</th>
                                        <th scope="col">Recorded by</th>
                                        <th scope="col">Note</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach ($movements as $movement)
                                        <tr wire:key="recall-movement-{{ $movement->id }}">
                                            <td>{{ \App\Filament\Support\PhoneDetail::dateTime($movement->created_at) ?? '—' }}</td>
                                            <td>
                                                @if ($movement->customer)
                                                    {{ $movement->customer->name }}
                                                @else
                                                    <span class="aduu-muted">No customer recorded</span>
                                                @endif
                                            </td>
                                            <td class="aduu-num aduu-strong">{{ number_format(abs((int) $movement->quantity_change)) }}</td>
                                            <td>{{ $movement->user?->name ?? 'System' }}</td>
                                            <td class="aduu-wrap aduu-muted">{{ filled($movement->note) ? $movement->note : '—' }}</td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>

                        @if ($result['has_more'])
                            <div class="aduu-pad aduu-divider-top">
                                <x-filament::button color="gray" wire:click="showMore" wire:target="showMore">
                                    Show more records
                                </x-filament::button>
                            </div>
                        @endif
                    @endif
                </x-filament::section>
            @endforeach
        @endif
    @endif
</x-filament-panels::page>
