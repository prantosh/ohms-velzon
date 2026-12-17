@php $todayStr = \Carbon\Carbon::today()->toDateString(); @endphp

@forelse($groups as $g)
    @php $d = $g->doctor; @endphp
    <div class="card">
        <div class="card-body">
            <div class="d-flex align-items-start flex-wrap gap-3">
                <div class="doc-avatar">{{ strtoupper(substr(preg_replace('/^Dr\.?\s*/i', '', $d->doctor_name), 0, 1)) }}</div>
                <div style="min-width:240px; flex:0 0 300px;">
                    <h6 class="mb-1">
                        {{ $d->doctor_name }}
                        @if($d->doctor_status !== 'Active')
                            <span class="badge bg-warning-subtle text-warning">{{ $d->doctor_status }}</span>
                        @endif
                    </h6>
                    <div class="text-muted fs-12">
                        @if($d->specialisation)<span class="badge bg-info-subtle text-info">{{ $d->specialisation }}</span>@endif
                        @if($d->qualification) {{ $d->qualification }}@endif
                    </div>
                    <div class="text-muted fs-12 mt-1">
                        {{ $d->doctor_code }}
                        @if($d->mobile_no) · <i class="ri-phone-line"></i> {{ $d->mobile_no }}@endif
                        @if($d->consultation_fee_total) · Fee ₹{{ number_format($d->consultation_fee_total, 0) }}@endif
                    </div>
                    <div class="mt-2">
                        <span class="badge bg-primary">{{ $g->dates->count() }} {{ \Illuminate\Support\Str::plural('date', $g->dates->count()) }}</span>
                        <span class="badge bg-success">{{ $g->total }} {{ \Illuminate\Support\Str::plural('patient', $g->total) }}</span>
                    </div>
                </div>
                <div class="flex-grow-1">
                    @foreach($g->dates as $row)
                        @php $dt = \Carbon\Carbon::parse($row->appt_date); @endphp
                        <div class="date-chip {{ $row->appt_date === $todayStr ? 'today' : '' }}"
                             title="{{ $dt->format('l, d M Y') }}">
                            <span class="w">{{ $dt->format('D') }}</span>
                            <span class="d">{{ $dt->format('d M Y') }}</span>
                            <span class="n text-muted"><i class="ri-user-line"></i> {{ $row->patients }}</span>
                        </div>
                    @endforeach
                </div>
            </div>
        </div>
    </div>
@empty
    <div class="text-center text-muted py-5">
        <i class="ri-calendar-close-line fs-1 d-block mb-2"></i>{{ $empty }}
    </div>
@endforelse
