< !DOCTYPE html >
    <html>

        <head>

            <meta charset="utf-8">

                <title>
                    WhatsApp Message Detail
                </title>

@php
function whatsappSuccessRate2($sent, $failed)
{
    $attempted = $sent + $failed;
    if (!$attempted) return '0%';
    return round(($sent / $attempted) * 100) . '%';
}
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
                        font-size: 8.5px;
                        color: #000;
                        margin: 0;
                        padding: 0;
                    }

                    table {
                        width: 100%;
                        border-collapse: collapse;
                        margin-top: 8px;
                    }

                        table th,
                        table td {
                            border: 1px solid #000;
                            padding: 2.5px 4px;
                            vertical-align: top;
                            word-break: break-word;
                        }

                    .summary-table th,
                    .summary-table td {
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

                    .signature-section {
                        margin-top: 60px;
                    }
                </style>

        </head>

        <body>

@include('partials.pdf-header', ['reportTitle' => 'WHATSAPP MESSAGE DETAIL'])

<!-- =======================================================
     DATE / TOTALS
======================================================= -->

<table class="summary-table">

<tr>
    <td width="25%" class="label-blue">Date</td>
    <td>{{ $date->format('d-m-Y (l)') }}</td>

    <td width="25%" class="label-blue">Total Messages</td>
    <td>{{ $summary['total_count'] }}</td>
</tr>

<tr>
    <td class="label-blue">Sent</td>
    <td>{{ $summary['sent_count'] }}</td>

    <td class="label-blue">Failed</td>
    <td>{{ $summary['failed_count'] }}</td>
</tr>

<tr>
    <td class="label-blue">Skipped (Auto-Send Off)</td>
    <td>{{ $summary['skipped_count'] }}</td>

    <td class="label-blue">Success Rate</td>
    <td><b>{{ whatsappSuccessRate2($summary['sent_count'], $summary['failed_count']) }}</b></td>
</tr>

<tr>
    <td class="label-blue">Delivered to Phone</td>
    <td>{{ $summary['delivered_count'] ?? 0 }}</td>

    <td class="label-blue">Read by Patient</td>
    <td>{{ $summary['read_count'] ?? 0 }}</td>
</tr>

<tr>
    <td class="label-blue">Not Delivered</td>
    <td>{{ $summary['not_delivered_count'] ?? 0 }}</td>

    <td class="label-blue">Awaiting Receipt</td>
    <td>{{ max(0, $summary['sent_count'] - ($summary['delivered_count'] ?? 0) - ($summary['not_delivered_count'] ?? 0)) }}</td>
</tr>

<tr>
    <td class="label-blue">Printed By</td>
    <td colspan="3">{{ $printedBy }}</td>
</tr>

</table>

<!-- =======================================================
     MESSAGE DETAIL
======================================================= -->

<table>

<thead>
<tr>
    <th colspan="8" style="text-align:left; background-color:#e6e6e6;">
        Messages Sent On {{ $date->format('d-m-Y') }}
    </th>
</tr>
<tr>
    <th width="7%">Time</th>
    <th width="12%">Invoice / Appt No</th>
    <th width="14%">Patient / User</th>
    <th width="11%">Mobile No</th>
    <th width="11%">Type</th>
    <th width="7%">Status</th>
    <th width="14%">Delivery</th>
    <th>Message ID / Error</th>
</tr>
</thead>

<tbody>

@forelse($rows as $row)
<tr>
    <td>{{ $row['time_fmt'] }}</td>
    <td>{{ $row['invoice_no'] }}</td>
    <td>{{ $row['patient_name'] ?? '-' }}</td>
    <td>{{ $row['mobile_no'] }}</td>
    <td>{{ $row['type_label'] }}</td>
    <td class="text-center">{{ $row['status'] }}</td>
    <td>
        {{ $row['delivery_label'] ?? '-' }}
        @if(!empty($row['read_at_fmt']))<br><small>Read {{ $row['read_at_fmt'] }}</small>
        @elseif(!empty($row['delivered_at_fmt']))<br><small>Delivered {{ $row['delivered_at_fmt'] }}</small>
        @elseif(($row['delivery_status'] ?? null) === 'FAILED' && !empty($row['delivery_failure_reason']))<br><small>{{ $row['delivery_failure_reason'] }}</small>
        @endif
    </td>
    <td>{{ $row['status'] === 'SENT' ? ($row['message_id'] ?? '-') : ($row['response_preview'] ?? '-') }}</td>
</tr>
@empty
<tr>
    <td colspan="8" class="text-center">No WhatsApp messages found for this date.</td>
</tr>
@endforelse

</tbody>

</table>

@if(!empty($chatSessions))
<table>

<thead>
<tr>
    <th colspan="8" style="text-align:left; background-color:#e6e6e6;">
        Chatbot Sessions ({{ count($chatSessions) }})
    </th>
</tr>
<tr>
    <th width="8%">Started</th>
    <th width="10%">Last Message</th>
    <th width="12%">Mobile No</th>
    <th width="18%">WhatsApp Name</th>
    <th width="8%">Messages Received</th>
    <th width="8%">Bot Replies</th>
    <th width="14%">Outcome</th>
    <th>Appointment</th>
</tr>
</thead>

<tbody>
@foreach($chatSessions as $s)
<tr>
    <td>{{ $s['start_time'] }}</td>
    <td>{{ $s['last_time'] }}</td>
    <td>{{ $s['mobile'] }}</td>
    <td>{{ $s['name'] ?? '-' }}</td>
    <td class="text-end">{{ $s['messages_in'] }}</td>
    <td class="text-end">{{ $s['replies'] }}</td>
    <td>{{ $s['status'] }}</td>
    <td>{{ $s['appointments'] ?: '-' }}</td>
</tr>
@endforeach
</tbody>

</table>
@endif

<div class="signature-section">

<table border="0" style="border:none; margin:0;">

<tr>

<td class="no-border text-center">

_____________________

<br>

Prepared By ({{ $printedBy }})

</td>

</tr>

</table>

</div>

</body>

</html>
