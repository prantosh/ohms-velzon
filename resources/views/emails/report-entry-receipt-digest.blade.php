<!DOCTYPE html>
<html>

<head>
    <meta charset="utf-8">
</head>

<body style="font-family: Arial, sans-serif; font-size: 14px; color: #212529;">

    <p>Dear {{ $employee }},</p>

    <p>
        This is a system-generated record of the report entries you confirmed in the last hour
        ({{ count($receipts) }} {{ count($receipts) === 1 ? 'entry' : 'entries' }}). Please keep it for your records.
    </p>

    <table style="border-collapse: collapse; margin: 15px 0; width: 100%;" border="1" cellpadding="5">
        <thead style="background: #f1f3f5;">
            <tr>
                <th align="left">#</th>
                <th align="left">Date &amp; Time</th>
                <th align="left">Report</th>
                <th align="left">Invoice</th>
                <th align="left">Patient</th>
                <th align="left">Test / Item</th>
            </tr>
        </thead>
        <tbody>
            @foreach($receipts as $i => $r)
            <tr>
                <td>{{ $i + 1 }}</td>
                <td>{{ \Carbon\Carbon::parse($r['entered_at'])->format('d-m-Y H:i:s') }}</td>
                <td>{{ $r['kind_label'] }}</td>
                <td>{{ $r['invoice_no'] }}</td>
                <td>{{ $r['patient'] }}</td>
                <td>{{ $r['items'] }}</td>
            </tr>
            @endforeach
        </tbody>
    </table>

    @foreach($receipts as $i => $r)
        <hr style="margin: 20px 0;">
        <h4 style="margin-bottom: 6px;">
            #{{ $i + 1 }} &ndash; {{ $r['kind_label'] }} (report #{{ $r['report_id'] }}) &ndash; Invoice {{ $r['invoice_no'] }}
            &ndash; {{ $r['action'] === 'CONFIRM' ? 'Confirmed' : 'Saved' }}
            @if($r['is_correction']) <span style="color:#b02a37;">(Corrected)</span> @endif
        </h4>

        @forelse($r['fields'] as $field => $value)
            <div style="margin-bottom: 10px;">
                <div style="font-weight: bold;">{{ ucfirst(str_replace('_', ' ', $field)) }}</div>
                <div style="border: 1px solid #dee2e6; padding: 6px 8px;">
                    @if(str_contains($value, '<'))
                        {!! \App\Services\HtmlSanitizerService::sanitizeClinicalText($value) !!}
                    @else
                        {!! nl2br(e($value)) !!}
                    @endif
                </div>
            </div>
        @empty
            <p><em>No content entered.</em></p>
        @endforelse

        <p style="font-size: 12px; color: #6c757d;">Entry fingerprint (SHA-256): {{ $r['hash'] }}</p>
    @endforeach

    <p>Regards,<br>ABSSRK IT Team</p>

</body>

</html>
