@extends('layouts.master')

@section('title')
    Cash Transfer
@endsection

@section('css')
<link href="{{ URL::asset('build/libs/sweetalert2/sweetalert2.min.css') }}" rel="stylesheet" type="text/css" />
@endsection

@section('content')

@component('components.breadcrumb')
    @slot('li_1')
        Cash
    @endslot
    @slot('title')
        Cash Transfer
    @endslot
@endcomponent

<div class="alert alert-info">
    <i class="ri-exchange-funds-line"></i>
    Borrow cash from a colleague to pay a doctor. You can borrow exactly the amount you are short, from one colleague. The colleague hands you the cash and presses <b>Accept</b>;
    only then do both balances change. <b>You do not have to pay it back</b> -- it is the organisation's cash.
    Requests not accepted the same day expire.
</div>

<div class="card">
    <div class="card-header d-flex justify-content-between flex-wrap gap-2">
        <h5 class="card-title mb-0">Borrow Cash</h5>
        <span>Your cash in hand: <b id="myCash">-</b> &nbsp;|&nbsp; You can give: <b id="myAvailable">-</b> &nbsp;|&nbsp; You need <b id="myDoctorDue">-</b> for doctor payment<span id="myShortWrap" class="text-danger" style="display:none;"> (short by <b id="myShort"></b>)</span></span>
    </div>
    <div class="card-body">
        <div class="row g-3 align-items-end">
            <div class="col-md-4">
                <label class="form-label">Colleague</label>
                <select id="fromUser" class="form-select"></select>
            </div>
            <div class="col-md-2">
                <label class="form-label">Amount (&#8377;)</label>
                <input type="text" id="amount" class="form-control" readonly placeholder="Nothing to borrow">
            </div>
            <div class="col-md-4">
                <label class="form-label">Note</label>
                <input type="text" id="note" class="form-control" maxlength="255" placeholder="e.g. Dr. Sen's payment">
            </div>
            <div class="col-md-2">
                <button type="button" class="btn btn-primary w-100" id="requestBtn">Send Request</button>
            </div>
        </div>
    </div>
</div>

<div class="card">
    <div class="card-header d-flex justify-content-between">
        <h5 class="card-title mb-0">My Transfers</h5>
        <button type="button" class="btn btn-sm btn-light" id="refreshBtn"><i class="ri-refresh-line"></i> Refresh</button>
    </div>
    <div class="card-body">
        <div class="table-responsive">
            <table class="table table-bordered align-middle mb-0">
                <thead class="table-light">
                    <tr>
                        <th>Transfer No</th>
                        <th>Date</th>
                        <th>Details</th>
                        <th class="text-end">Amount</th>
                        <th>Status</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody id="transferBody"></tbody>
            </table>
        </div>
    </div>
</div>

@endsection

@section('script')
<script src="{{ URL::asset('build/libs/sweetalert2/sweetalert2.min.js') }}"></script>
<script src="{{ URL::asset('build/js/pages/cash-transfer.init.js') }}"></script>
@endsection
