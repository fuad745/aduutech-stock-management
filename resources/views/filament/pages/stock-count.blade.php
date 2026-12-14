<x-filament-panels::page>
    @php
        $canManage = $this->canManage();
        $activeSession = $this->getActiveSession();

        $statusLabels = [
            \App\Models\StockCountSession::STATUS_IN_PROGRESS => 'In progress',
            \App\Models\StockCountSession::STATUS_COMPLETED => 'Completed',
            \App\Models\StockCountSession::STATUS_CANCELLED => 'Cancelled',
        ];
        $statusColors = [
            \App\Models\StockCountSession::STATUS_IN_PROGRESS => 'warning',
            \App\Models\StockCountSession::STATUS_COMPLETED => 'success',
            \App\Models\StockCountSession::STATUS_CANCELLED => 'gray',
        ];
    @endphp

    @if ($activeSession)
        {{-- ============================================================
             Counting sheet for the opened session
             ============================================================ --}}
        @php
            $inProgress = $activeSession->isInProgress();
            $editable = $inProgress && $canManage;

            $total = $activeSession->items->count();
            $counted = $activeSession->items->whereNotNull('counted_quantity')->count();
            $percent = $total > 0 ? (int) round($counted / $total * 100) : 0;

            // While in progress, completing posts "counted − live quantity".
            $differing = $activeSession->items
                ->filter(fn ($item) => (int) (($inProgress ? $item->live_discrepancy : $item->discrepancy) ?? 0) !== 0)
                ->count();
            $uncounted = $total - $counted;

            $completeConfirm = ($differing === 0
                    ? 'Complete this count? No counted line differs from the system, so stock will not change.'
                    : "Complete this count? {$differing} " . ($differing === 1 ? 'line differs' : 'lines differ') . ' from the system and will be adjusted to the counted quantity.')
                . ($uncounted > 0 ? " {$uncounted} " . ($uncounted === 1 ? 'line has' : 'lines have') . ' not been counted and will be left unchanged.' : '')
                . ' This cannot be undone.';
        @endphp

        <div>
            <x-filament::button
                color="gray"
                icon="heroicon-m-arrow-left"
                wire:click="$set('activeSessionId', null)"
            >
                All stock counts
            </x-filament::button>
        </div>

        <x-filament::section class="aduu-flush">
            <div class="aduu-pad aduu-stack-sm">
                <div class="aduu-split">
                    <div>
                        <h2 class="aduu-title aduu-title-lg">{{ $activeSession->name }}</h2>
                        <p class="aduu-hint">
                            <span class="aduu-num">{{ number_format($counted) }} of {{ number_format($total) }} counted</span>
                            @if ($counted > 0)
                                · <span class="aduu-num">{{ number_format($differing) }}</span>
                                {{ $differing === 1 ? 'difference' : 'differences' }}
                            @endif
                        </p>
                    </div>

                    <x-filament::badge :color="$statusColors[$activeSession->status] ?? 'gray'">
                        {{ $statusLabels[$activeSession->status] ?? ucfirst((string) $activeSession->status) }}
                    </x-filament::badge>
                </div>

                <div
                    class="aduu-progress"
                    role="progressbar"
                    aria-label="Lines counted"
                    aria-valuemin="0"
                    aria-valuemax="{{ $total }}"
                    aria-valuenow="{{ $counted }}"
                >
                    <span style="width: {{ $percent }}%"></span>
                </div>

                @if ($editable)
                    <div class="aduu-actions">
                        <x-filament::button
                            icon="heroicon-m-check"
                            wire:click="completeSession({{ $activeSession->id }})"
                            wire:confirm="{{ $completeConfirm }}"
                        >
                            Complete count
                        </x-filament::button>

                        <x-filament::button
                            color="danger"
                            outlined
                            wire:click="cancelSession({{ $activeSession->id }})"
                            wire:confirm="Cancel this count? Everything entered so far is discarded and stock is not changed."
                        >
                            Cancel count
                        </x-filament::button>
                    </div>

                    <p class="aduu-hint">
                        Each line is saved when you leave its field. Lines left blank are not adjusted.
                    </p>
                @elseif ($inProgress)
                    <p class="aduu-hint">You can view this count, but only storekeepers and admins can enter quantities.</p>
                @endif
            </div>

            @if ($total === 0)
                <div class="aduu-divider-top">
                    <x-filament::empty-state
                        class="aduu-empty"
                        icon="heroicon-o-clipboard-document-check"
                        icon-color="gray"
                        heading="Nothing to count"
                        description="There were no products when this count was started."
                    />
                </div>
            @else
                <div x-data="{ q: '', todo: false }">
                    <div class="aduu-pad aduu-divider-top aduu-inline-form">
                        <div class="aduu-field">
                            <label class="aduu-label" for="stock-count-filter">Find a product</label>
                            <x-filament::input.wrapper prefix-icon="heroicon-m-magnifying-glass">
                                <x-filament::input
                                    type="search"
                                    id="stock-count-filter"
                                    x-model.debounce.150ms="q"
                                    placeholder="Product name or lot number"
                                    autocomplete="off"
                                />
                            </x-filament::input.wrapper>
                        </div>

                        <label class="aduu-check">
                            <x-filament::input.checkbox x-model="todo" />
                            <span>Only lines not counted yet</span>
                        </label>
                    </div>

                    <div class="aduu-divider-top">
                        @foreach ($activeSession->items as $item)
                            @php
                                $batch = $item->batch;
                                $productName = $item->product?->product_name ?? 'Deleted product';
                                $system = $inProgress ? ($item->live_quantity ?? $item->system_quantity) : $item->system_quantity;
                                $diff = $inProgress ? ($item->live_discrepancy ?? $item->discrepancy) : $item->discrepancy;
                                $isCounted = $item->counted_quantity !== null;
                                $gone = $inProgress && $item->live_quantity === null;
                                $expired = $batch && $batch->isExpired();
                                $inputId = 'stock-count-line-' . $item->id;
                            @endphp

                            <div
                                class="aduu-count-line"
                                wire:key="count-line-{{ $item->id }}"
                                data-search="{{ mb_strtolower($productName . ' ' . ($batch?->lot_number ?? '')) }}"
                                data-counted="{{ $isCounted ? '1' : '0' }}"
                                x-show="(q.trim() === '' || $el.dataset.search.includes(q.trim().toLowerCase())) && (! todo || $el.dataset.counted === '0')"
                            >
                                <div class="aduu-count-info">
                                    <div class="aduu-title aduu-title-lg">{{ $productName }}</div>
                                    <div class="aduu-hint">
                                        @if ($item->is_unbatched)
                                            No lot
                                        @else
                                            Lot {{ $batch?->lot_number ?? 'deleted' }}
                                            @if ($batch?->expiry_date)
                                                · expires {{ $batch->expiry_date->format('M j, Y') }}
                                            @elseif ($batch)
                                                · no expiry date
                                            @endif
                                        @endif
                                    </div>
                                    @if ($expired || $gone)
                                        <div class="aduu-actions">
                                            @if ($expired)
                                                <x-filament::badge color="danger" size="sm">Expired</x-filament::badge>
                                            @endif
                                            @if ($gone)
                                                <x-filament::badge color="gray" size="sm">Removed since the count started</x-filament::badge>
                                            @endif
                                        </div>
                                    @endif
                                </div>

                                <div class="aduu-count-status">
                                    @if (! $isCounted)
                                        <x-filament::badge color="gray">Not counted</x-filament::badge>
                                    @elseif ((int) $diff === 0)
                                        <x-filament::badge color="success" icon="heroicon-m-check">Matches</x-filament::badge>
                                    @elseif ($diff > 0)
                                        <x-filament::badge color="warning">+{{ number_format($diff) }} over</x-filament::badge>
                                    @else
                                        <x-filament::badge color="danger">−{{ number_format(abs($diff)) }} short</x-filament::badge>
                                    @endif
                                </div>

                                <div class="aduu-count-system aduu-hint">
                                    In system: <span class="aduu-num aduu-strong">{{ number_format((int) $system) }}</span>
                                    @unless ($editable)
                                        · Counted:
                                        <span class="aduu-num aduu-strong">{{ $isCounted ? number_format((int) $item->counted_quantity) : '—' }}</span>
                                    @endunless
                                </div>

                                @if ($editable)
                                    <form
                                        class="aduu-count-form"
                                        x-data="{
                                            count: @js($isCounted ? (string) $item->counted_quantity : ''),
                                            note: @js((string) $item->note),
                                            sent: null,
                                            save() {
                                                const signature = this.count + '|' + this.note
                                                if (signature === this.sent) return
                                                this.sent = signature
                                                $wire.saveCount(@js($item->id), this.count, this.note)
                                            },
                                        }"
                                        x-on:submit.prevent="save()"
                                    >
                                        <div class="aduu-count-entry aduu-field">
                                        <label class="aduu-label" for="{{ $inputId }}">Counted</label>
                                        <x-filament::input.wrapper :valid="! $errors->has('count.' . $item->id)">
                                            <x-filament::input
                                                type="text"
                                                inputmode="numeric"
                                                pattern="[0-9,]*"
                                                autocomplete="off"
                                                enterkeyhint="done"
                                                id="{{ $inputId }}"
                                                x-model="count"
                                                x-on:change="save()"
                                                placeholder="0"
                                            />
                                        </x-filament::input.wrapper>
                                        @error('count.' . $item->id)
                                            <p class="aduu-error">{{ $message }}</p>
                                        @enderror

                                        </div>

                                        <div class="aduu-count-note aduu-field">
                                        <label class="aduu-label" for="{{ $inputId }}-note">Note (optional)</label>
                                        <x-filament::input.wrapper :valid="! $errors->has('note.' . $item->id)">
                                            <x-filament::input
                                                type="text"
                                                maxlength="255"
                                                autocomplete="off"
                                                enterkeyhint="done"
                                                id="{{ $inputId }}-note"
                                                x-model="note"
                                                x-on:change="save()"
                                                placeholder="e.g. damaged box"
                                            />
                                        </x-filament::input.wrapper>
                                        @error('note.' . $item->id)
                                            <p class="aduu-error">{{ $message }}</p>
                                        @enderror
                                        </div>
                                    </form>
                                @elseif (filled($item->note))
                                    <div class="aduu-count-note aduu-hint">Note: {{ $item->note }}</div>
                                @endif
                            </div>
                        @endforeach
                    </div>
                </div>
            @endif
        </x-filament::section>
    @else
        {{-- ============================================================
             Start / resume, and the list of counts
             ============================================================ --}}
        @php
            $inProgressSession = $this->getInProgressSession();
            $sessions = $this->getSessions();
        @endphp

        @if ($inProgressSession)
            <x-filament::section
                heading="Count in progress"
                description="Only one stock count can be open at a time. Complete or cancel it before starting another."
            >
                <div class="aduu-split">
                    <div>
                        <div class="aduu-title aduu-title-lg">{{ $inProgressSession->name }}</div>
                        <div class="aduu-hint">Started {{ \App\Filament\Support\PhoneDetail::dateTime($inProgressSession->created_at) }}</div>
                    </div>

                    <x-filament::button
                        icon="heroicon-m-arrow-right"
                        icon-position="after"
                        wire:click="openSession({{ $inProgressSession->id }})"
                    >
                        {{ $canManage ? 'Resume count' : 'View count' }}
                    </x-filament::button>
                </div>
            </x-filament::section>
        @elseif ($canManage)
            <x-filament::section
                heading="Start a stock count"
                description="Creates a counting sheet with one line for every lot in stock, plus one line per product for stock that is not in a lot."
            >
                <div class="aduu-stack-sm">
                <form wire:submit="startNewSession" class="aduu-inline-form">
                    <div class="aduu-field">
                        <label class="aduu-label" for="stock-count-name">Name</label>
                        <x-filament::input.wrapper :valid="! $errors->has('newSessionName')">
                            <x-filament::input
                                type="text"
                                id="stock-count-name"
                                wire:model="newSessionName"
                                placeholder="e.g. December 2026 count"
                                maxlength="255"
                                autocomplete="off"
                            />
                        </x-filament::input.wrapper>
                    </div>

                    <x-filament::button type="submit" icon="heroicon-m-plus" wire:target="startNewSession">
                        Start count
                    </x-filament::button>
                </form>

                @error('newSessionName')
                    <p class="aduu-error">{{ $message }}</p>
                @enderror
                </div>
            </x-filament::section>
        @endif

        <x-filament::section heading="Stock counts" class="aduu-flush">
            @if ($sessions->isEmpty())
                <x-filament::empty-state
                    class="aduu-empty"
                    icon="heroicon-o-clipboard-document-check"
                    icon-color="gray"
                    heading="No stock counts yet"
                    :description="$canManage
                        ? 'Start a count above to check the shelves against the system.'
                        : 'Counts started by a storekeeper or admin will appear here.'"
                />
            @else
                <ul class="aduu-list">
                    @foreach ($sessions as $session)
                        @php $isOpen = $session->isInProgress(); @endphp
                        <li class="aduu-list-item" wire:key="count-session-{{ $session->id }}">
                            <div class="aduu-stack-xs">
                                <div class="aduu-actions">
                                    <span class="aduu-title">{{ $session->name }}</span>
                                    <x-filament::badge :color="$statusColors[$session->status] ?? 'gray'" size="sm">
                                        {{ $statusLabels[$session->status] ?? ucfirst((string) $session->status) }}
                                    </x-filament::badge>
                                </div>

                                <div class="aduu-hint">
                                    Started {{ \App\Filament\Support\PhoneDetail::dateTime($session->created_at) }}
                                    @if ($session->creator)
                                        by {{ $session->creator->name }}
                                    @endif
                                    @if ($session->completed_at)
                                        · completed {{ \App\Filament\Support\PhoneDetail::dateTime($session->completed_at) }}
                                        @if ($session->completer)
                                            by {{ $session->completer->name }}
                                        @endif
                                    @endif
                                </div>

                                <div class="aduu-hint aduu-num">
                                    {{ number_format($session->counted_items_count) }} of {{ number_format($session->items_count) }} counted
                                </div>
                            </div>

                            <x-filament::button
                                :color="$isOpen && $canManage ? 'primary' : 'gray'"
                                size="sm"
                                wire:click="openSession({{ $session->id }})"
                            >
                                {{ $isOpen && $canManage ? 'Resume' : 'View' }}
                            </x-filament::button>
                        </li>
                    @endforeach
                </ul>
            @endif
        </x-filament::section>
    @endif
</x-filament-panels::page>
