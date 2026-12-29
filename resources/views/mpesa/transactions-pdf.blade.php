<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <title>@lang('payment.mpesa_transactions')</title>
    <style>
        @page { margin: 30px 34px; }
        body { font-family: DejaVu Sans, sans-serif; font-size: 8px; color: #233247; }
        table { width: 100%; border-collapse: collapse; table-layout: fixed; }
        .report-header { background: #124d38; color: #fff; }
        .report-header td { padding: 14px 16px; vertical-align: middle; }
        .report-title { width: 64%; font-size: 18px; font-weight: bold; }
        .report-total { text-align: right; }
        .report-total-label { display: block; color: #d3efde; font-size: 8px; font-weight: bold; }
        .report-total-value { display: block; margin-top: 4px; font-size: 17px; font-weight: bold; }
        .filter-heading { padding: 9px 10px 6px; background: #e5f5ec; color: #155e37; font-weight: bold; }
        .filter-table { margin-bottom: 14px; }
        .filter-table td { padding: 7px 10px; border: 1px solid #dce8e1; vertical-align: top; word-wrap: break-word; }
        .filter-label { display: block; margin-bottom: 3px; color: #526b5b; font-size: 7px; font-weight: bold; text-transform: uppercase; }
        .filter-value { color: #172b4d; font-size: 9px; font-weight: bold; }
        .transaction-table thead { display: table-header-group; }
        .transaction-table tr { page-break-inside: avoid; }
        .transaction-table th, .transaction-table td { border: 1px solid #dce8e1; padding: 4px 5px; text-align: left; vertical-align: top; word-wrap: break-word; }
        .transaction-table th { padding-top: 6px; padding-bottom: 6px; background: #16834b; color: #fff; font-size: 7px; }
        .transaction-table td { white-space: pre-line; }
        .transaction-table tbody tr:nth-child(even) td { background: #f7fbf8; }
        .transaction-table .amount { text-align: right; }
        .empty { padding: 16px !important; color: #64748b; text-align: center !important; }
    </style>
</head>
<body>
    <table class="report-header">
        <tr>
            <td class="report-title">@lang('payment.mpesa_transactions')</td>
            <td class="report-total">
                <span class="report-total-label">@lang('payment.mpesa_transactions_confirmed_total')</span>
                <span class="report-total-value">{{ number_format((float) $confirmedTotal, 2) }}</span>
            </td>
        </tr>
    </table>
    <div class="filter-heading">@lang('payment.mpesa_transactions_export_filters')</div>
    <table class="filter-table">
        <colgroup><col width="25%"><col width="25%"><col width="25%"><col width="25%"></colgroup>
        <tbody>
            @foreach (array_chunk($filters, 4, true) as $group)
                <tr>
                    @foreach ($group as $label => $value)
                        <td colspan="{{ count($group) === 1 ? 4 : 1 }}">
                            <span class="filter-label">{{ $label }}</span>
                            <span class="filter-value">{{ $value }}</span>
                        </td>
                    @endforeach
                </tr>
            @endforeach
        </tbody>
    </table>
    <table class="transaction-table">
        <colgroup>
            <col width="14%"><col width="10%"><col width="9%"><col width="14%"><col width="11%">
            <col width="10%"><col width="11%"><col width="12%"><col width="9%">
        </colgroup>
        <thead><tr>@foreach ($headings as $heading)<th scope="col">{{ $heading }}</th>@endforeach</tr></thead>
        <tbody>
        @forelse ($rows as $row)
            <tr>@foreach ($row as $index => $value)<td class="{{ $index === 5 ? 'amount' : '' }}">{{ $index === 5 ? number_format($value, 2) : $value }}</td>@endforeach</tr>
        @empty
            <tr><td class="empty" colspan="{{ count($headings) }}">@lang('payment.mpesa_transactions_empty')</td></tr>
        @endforelse
        </tbody>
    </table>
</body>
</html>
