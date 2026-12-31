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

@if($isAdmin)
<div class="card" id="historyCard">
    <div class="card-header">
        <h5 class="card-title mb-0">All Employees' Transfers</h5>
    </div>
    <div class="card-body">
        <div class="row g-3 align-items-end mb-3">
            <div class="col-md-2">
                <label class="form-label">From Date</label>
                <input type="date" id="historyFrom" class="form-control">
            </div>
            <div class="col-md-2">
                <label class="form-label">To Date</label>
                <input type="date" id="historyTo" class="form-control">
            </div>
            <div class="col-md-4">
                <label class="form-label">Employee</label>
                <select id="historyUser" class="form-select">
                    <option value="">All employees</option>
                    @foreach($employees as $employee)
                        <option value="{{ $employee->id }}">{{ $employee->name }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-md-2">
                <label class="form-label">Status</label>
                <select id="historyStatus" class="form-select">
                    <option value="">All</option>
                    <option value="REQUESTED">Requested</option>
                    <option value="ACCEPTED">Accepted</option>
                    <option value="REJECTED">Rejected</option>
                    <option value="CANCELLED">Cancelled</option>
                    <option value="EXPIRED">Expired</option>
                </select>
            </div>
            <div class="col-md-2">
                <button type="button" class="btn btn-light w-100" id="historyReset">Clear Filters</button>
            </div>
        </div>
        <div class="table-responsive">
            <table class="table table-bordered align-middle mb-0">
                <thead class="table-light">
                    <tr>
                        <th>Transfer No</th>
                        <th>Date</th>
                        <th>Cash Given By</th>
                        <th>Requested By</th>
                        <th class="text-end">Amount</th>
                        <th>Status</th>
                        <th>Responded At</th>
                        <th>Note</th>
                    </tr>
                </thead>
                <tbody id="historyBody"></tbody>
            </table>
        </div>
        <div class="d-flex justify-content-between align-items-center mt-3">
            <span class="text-muted" id="historyInfo"></span>
            <div>
                <button type="button" class="btn btn-sm btn-light" id="historyPrev">Previous</button>
                <button type="button" class="btn btn-sm btn-light" id="historyNext">Next</button>
            </div>
        </div>
    </div>
</div>
@endif

@endsection

@section('script')
<script src="{{ URL::asset('build/libs/sweetalert2/sweetalert2.min.js') }}"></script>
<script src="{{ URL::asset('build/js/pages/cash-transfer.init.js') }}?v={{ @filemtime(public_path('build/js/pages/cash-transfer.init.js')) }}"></script>
@endsection
