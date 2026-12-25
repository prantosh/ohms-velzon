< !DOCTYPE html >
    <html>

        <head>

            <meta charset="utf-8">

                <title>
                    Cash Submission Category Wise Summary
                </title>

@php

function fmtMoney4($v)
{
    return number_format((float) ($v ?? 0), 2);
}

$netCashFormatter = new \NumberFormatter("en", \NumberFormatter::SPELLOUT);
$depositAfterTransfers = round((float) ($grandTotal['amount_to_deposit'] ?? 0) + $transfers['in'] - $transfers['out'], 2);
$netCashInWords = ucwords($netCashFormatter->format(max(0, $depositAfterTransfers)));
@endphp

                <style>

                    @page {
                            margin-top: 1in;
                            margin-right: 40px;
                            margin-bottom: 40px;
                            margin-left: 40px;
                        }

                    @page :first {
                            margin-top: 0.4in;
                        }

                    body {
                        font-family: DejaVu Sans, sans-serif;
                        font-size: 9px;
                        color: #000;
                        margin: 0;
                        padding: 0;
                    }

                    table {
                        width: 100%;
                        border-collapse: collapse;
                        margin-top: 10px;
                    }

                        table th,
                        table td {
                            border: 1px solid #000;
                            padding: 4px 6px;
                            vertical-align: top;
                        }

                    .header-table th,
                    .header-table td {
                        border: 1px solid #ccc;
                    }

                    .text-end {
                        text-align: right;
                    }

                    .text-center {
                        text-align: center;
                    }

                    .no-border,
                    .no-border td {
                        border: none;
                    }

                    .label-blue {
                        color: #000;
                        font-weight: bold;
                    }

                    table thead th {
                        color: #000;
                        font-weight: bold;
                        text-align: center;
                    }

                    .total-row td {
                        font-weight: bold;
                        background-color: #f2f2f2;
                    }

                    .signature-section {
                        margin-top: 45px;
                    }
                </style>

        </head>

        <body>

@include('partials.pdf-header', ['reportTitle' => 'DAILY CASH SUBMISSION - CATEGORY WISE SUMMARY'])

<!-- =======================================================
     USER / DATE
======================================================= -->

<table class="header-table">

<tr>
    <td width="25%" class="label-blue">User</td>
    <td>{{ $user->name }} ({{ $user->role }})</td>

    <td width="25%" class="label-blue">Date</td>
    <td>{{ $date->format('d-m-Y (l)') }}</td>
</tr>

</table>

<!-- =======================================================
     CATEGORY WISE SUMMARY
======================================================= -->

<table>

<thead>
<tr>
    <th style="text-align:left;">Category</th>
    <th width="12%">Collection (Cash)</th>
    <th width="12%">Collection (Non-Cash)</th>
    <th width="11%">Collection (Total)</th>
    <th width="9%">Refund</th>
    <th width="12%">Doctor Payment (via Cash)</th>
    <th width="12%">Doctor Payment (via Non-Cash)</th>
    <th width="12%">Amount To Deposit</th>
</tr>
</thead>

<tbody>

@forelse($rows as $row)
<tr>
    <td>{{ $row['item_name'] }}</td>
    <td class="text-end">{{ fmtMoney4($row['cash_collected']) }}</td>
    <td class="text-end">{{ fmtMoney4($row['non_cash_collected']) }}</td>
    <td class="text-end">{{ fmtMoney4($row['total_collected']) }}</td>
    <td class="text-end">{{ fmtMoney4($row['refund']) }}</td>
    <td class="text-end">{{ fmtMoney4($row['doctor_payment_cash_source']) }}</td>
    <td class="text-end">{{ fmtMoney4($row['doctor_payment_non_cash_source']) }}</td>
    <td class="text-end">{{ fmtMoney4($row['amount_to_deposit']) }}</td>
</tr>
@empty
<tr>
    <td colspan="8" class="text-center">No cash transactions found for this date.</td>
</tr>
@endforelse

<tr class="total-row">
    <td>Grand Total</td>
    <td class="text-end">{{ fmtMoney4($grandTotal['cash_collected']) }}</td>
    <td class="text-end">{{ fmtMoney4($grandTotal['non_cash_collected']) }}</td>
    <td class="text-end">{{ fmtMoney4($grandTotal['total_collected']) }}</td>
    <td class="text-end">{{ fmtMoney4($grandTotal['refund']) }}</td>
    <td class="text-end">{{ fmtMoney4($grandTotal['doctor_payment_cash_source']) }}</td>
    <td class="text-end">{{ fmtMoney4($grandTotal['doctor_payment_non_cash_source']) }}</td>
    <td class="text-end">{{ fmtMoney4($grandTotal['amount_to_deposit']) }}</td>
</tr>

</tbody>

</table>

<p style="font-size:8px; color:#555; margin-top:4px;">
    Doctor payment is always disbursed in cash by this user -- the two Doctor Payment columns above only split that
    same cash outflow by how the underlying patient payment was originally collected.
</p>

@if(!empty($handover))
<!-- what each category's accountant actually receives -->
<table style="page-break-inside: avoid;">
<thead>
<tr>
    <th colspan="5" style="text-align:left;">Cash To Hand Over By Category</th>
</tr>
<tr>
    <th style="text-align:left;">Category</th>
    <th width="17%">Amount To Deposit</th>
    <th width="17%">Received (+) / Given (-) Colleague</th>
    <th width="17%">Covered By (+) / Used For (-) Other Category</th>
    <th width="17%">Cash To Hand Over</th>
</tr>
</thead>
<tbody>
@foreach($handover['rows'] as $row)
<tr>
    <td>{{ $row['item_name'] }}</td>
    <td class="text-end">{{ fmtMoney4($row['position']) }}</td>
    <td class="text-end">{{ fmtMoney4($row['transfer']) }}</td>
    <td class="text-end">{{ fmtMoney4($row['cover']) }}</td>
    <td class="text-end"><b>{{ fmtMoney4($row['handover']) }}</b></td>
</tr>
@endforeach
<tr class="total-row">
    <td>Total</td>
    <td class="text-end">{{ fmtMoney4($handover['totals']['position']) }}</td>
    <td class="text-end">{{ fmtMoney4($handover['totals']['transfer']) }}</td>
    <td class="text-end">{{ fmtMoney4($handover['totals']['cover']) }}</td>
    <td class="text-end">{{ fmtMoney4($handover['totals']['handover']) }}</td>
</tr>
</tbody>
</table>
@endif

<table class="header-table">
@if(!empty($transfers['rows']))
<tr>
    <td class="label-blue">Received From / Given To Colleague</td>
    <td colspan="3">+ Rs. {{ fmtMoney4($transfers['in']) }} / - Rs. {{ fmtMoney4($transfers['out']) }}</td>
</tr>
<tr>
    <td class="label-blue">Cash To Deposit After Transfers</td>
    <td colspan="3"><b>Rs. {{ fmtMoney4(max(0, $depositAfterTransfers)) }}</b></td>
</tr>
@endif
<tr>
    <td width="25%" class="label-blue">Amount To Deposit (In Words)</td>
    <td colspan="3">Rupees {{ $netCashInWords }} Only</td>
</tr>
<tr>
    <td class="label-blue">Print Date/Time</td>
    <td colspan="3">{{ now()->format('d-m-Y h:i A') }}</td>
</tr>
</table>

<div class="signature-section">

<table border="0" style="border:none; margin:0;">

<tr>

<td class="no-border text-center" style="width:45%;">

_____________________

<br>

Submitted By ({{ $user->name }})

</td>

<td class="no-border" style="width:10%;"></td>

<td class="no-border text-center" style="width:45%;">

_____________________

<br>

Received By (Accounts)

</td>

</tr>

</table>

</div>

</body>

</html>
