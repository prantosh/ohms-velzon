@auth
@php
    // rescue(): every page includes this, so it must not break if the table
    // has not been migrated yet.
    $pendingCashRequests = rescue(fn() => \Illuminate\Support\Facades\DB::table('cash_transfers')
        ->where('from_user_id', auth()->id())
        ->where('status', 'REQUESTED')
        ->whereDate('transfer_date', now()->toDateString())
        ->count(), 0, false);
@endphp
@if($pendingCashRequests > 0 && !request()->routeIs('cash-transfer.*'))
<div class="alert alert-warning">
    <i class="ri-exchange-funds-line"></i>
    {{ $pendingCashRequests }} cash request(s) from colleagues are waiting for you.
    <a href="{{ route('cash-transfer.index') }}" class="alert-link">Open Cash Transfer</a>
</div>
@endif
@endauth
