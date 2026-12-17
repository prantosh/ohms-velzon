@if(!empty($rows))
    <div class="text-muted" style="font-size:11px;line-height:1.3;">
        <div class="fw-semibold">Pending settlement by collection date</div>
        @foreach(array_slice($rows, 0, 5) as $r)
            <div>{{ \Carbon\Carbon::parse($r['date'])->format('d-m-Y') }}: ₹ {{ number_format($r['amount'], 0) }}</div>
        @endforeach
        @if(count($rows) > 5)
            <div>+{{ count($rows) - 5 }} more date(s)</div>
        @endif
    </div>
@endif
