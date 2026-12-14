{{--
    Per-employee stock movement totals. Shared by the dashboard widget and the
    stock & sales report.

    $rows: collection of rows with user_id, employee_name, total_movements,
           total_added, total_removed, net_change, sales_revenue and
           last_movement (already converted to the display timezone).
--}}
<div class="aduu-table-wrap" tabindex="0" role="region" aria-label="Stock movements by employee">
    <table class="aduu-table">
        <thead>
            <tr>
                <th scope="col">Employee</th>
                <th scope="col" class="aduu-num">Movements</th>
                <th scope="col" class="aduu-num">Added</th>
                <th scope="col" class="aduu-num">Removed</th>
                <th scope="col" class="aduu-num">Net change</th>
                <th scope="col" class="aduu-num">Sales</th>
                <th scope="col">Last activity</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($rows as $row)
                @php
                    $net = (int) $row->net_change;
                    $added = (int) $row->total_added;
                    $removed = (int) $row->total_removed;
                @endphp
                <tr>
                    <td>
                        @if ($row->user_id)
                            <x-filament::link :href="\App\Filament\Resources\Employees\EmployeeResource::getUrl('view', ['record' => $row->user_id])">
                                {{ $row->employee_name }}
                            </x-filament::link>
                        @else
                            {{ $row->employee_name }}
                        @endif
                    </td>
                    <td class="aduu-num">{{ number_format((int) $row->total_movements) }}</td>
                    <td @class(['aduu-num', 'aduu-pos' => $added > 0])>{{ $added > 0 ? '+' : '' }}{{ number_format($added) }}</td>
                    <td @class(['aduu-num', 'aduu-neg' => $removed > 0])>{{ $removed > 0 ? '−' : '' }}{{ number_format($removed) }}</td>
                    <td @class(['aduu-num', 'aduu-strong', 'aduu-pos' => $net > 0, 'aduu-neg' => $net < 0])>{{ $net > 0 ? '+' : ($net < 0 ? '−' : '') }}{{ number_format(abs($net)) }}</td>
                    <td class="aduu-num">{{ number_format((float) $row->sales_revenue, 2) }} ETB</td>
                    <td class="aduu-muted">
                        {{ $row->last_movement ? \Carbon\Carbon::parse($row->last_movement)->format('M j, Y H:i') : '—' }}
                    </td>
                </tr>
            @endforeach
        </tbody>
    </table>
</div>
