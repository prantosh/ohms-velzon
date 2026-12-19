@extends('layouts.master')

@section('title')
Diagnostic Invoice
@endsection

@section('css')



<link href="{{ URL::asset('build/libs/sweetalert2/sweetalert2.min.css') }}"
      rel="stylesheet">

<link rel="stylesheet"
      href="https://cdn.datatables.net/1.13.6/css/dataTables.bootstrap5.min.css">

<style>
    /* Invoice table */
    #invoiceTable {
        font-size: 11px;
        table-layout: fixed;
        min-width: 1320px;
    }

    #invoiceTable th,
    #invoiceTable td {
        padding: 6px 8px !important;
        vertical-align: middle;
    }

    #invoiceTable th:nth-child(-n+2),
    #invoiceTable td:nth-child(-n+2) {
        white-space: nowrap;
    }

    #invoiceTable .invoice-action-cell {
        white-space: nowrap;
    }

    /* DataTables controls */
    .dataTables_wrapper {
        font-size: 11px;
    }

    .dataTables_length,
    .dataTables_filter,
    .dataTables_info,
    .dataTables_paginate {
        font-size: 11px;
    }

    .dataTables_filter input {
        height: 28px;
        font-size: 11px;
        padding: 2px 6px;
    }

    .dataTables_length select {
        height: 28px;
        font-size: 11px;
        padding: 2px 20px 2px 6px;
    }

    .page-link {
        font-size: 11px;
        padding: 0.25rem 0.5rem;
    }

    /* Pathology/Non-Pathology tabs -- solid filled like the "Create
       Diagnostic Invoice" button above them, instead of Bootstrap's
       default muted-background active-tab look. */
    #invoicePaymentTabs .nav-link {
        padding: 0.25rem 0.9rem;
        font-size: 12px;
        border: 1px solid var(--vz-primary);
        margin-right: 6px;
        color: var(--vz-primary);
    }

    #invoicePaymentTabs .nav-link.active {
        background-color: var(--vz-primary);
        color: #fff;
    }

    #invoiceCategoryTabs .nav-link.active {
        background-color: var(--vz-primary);
        border-color: var(--vz-primary);
        color: #fff;
    }
</style>

@endsection

@section('content')

<div class="container-fluid">

    <div class="card">

        <div class="card-header d-flex justify-content-between align-items-center">

            <h4 class="card-title mb-0">
                Diagnostic Invoice
            </h4>

            <a href="{{ url('/diagnostic-invoice/create') }}"
               class="btn btn-primary">

                <i class="ri-add-line"></i>

                Create Diagnostic Invoice

            </a>

        </div>

        <div class="card-body">

            <div class="d-flex flex-wrap justify-content-between align-items-center mb-3">

                <ul class="nav nav-tabs mb-0" id="invoiceCategoryTabs">

                    <li class="nav-item">
                        <a class="nav-link active"
                           href="javascript:void(0)"
                           data-category="PATHOLOGY">
                            Pathology
                        </a>
                    </li>

                    <li class="nav-item">
                        <a class="nav-link"
                           href="javascript:void(0)"
                           data-category="NON_PATHOLOGY">
                            Non-Pathology
                        </a>
                    </li>

                </ul>

                <div class="d-flex align-items-center gap-2">

                <button type="button" class="btn btn-sm btn-danger" id="invoiceListPdfBtn"
                        title="Print the Payment Due list (current category and search) as PDF">
                    <i class="ri-file-pdf-line"></i> Print PDF
                </button>

                <div class="btn-group" id="invoiceDaysFilter" role="group">

                    <button type="button" class="btn btn-sm btn-primary" data-days="3">3 Days</button>
                    <button type="button" class="btn btn-sm btn-outline-primary" data-days="7">7 Days</button>
                    <button type="button" class="btn btn-sm btn-outline-primary" data-days="15">15 Days</button>
                    <button type="button" class="btn btn-sm btn-outline-primary" data-days="30">30 Days</button>
                    <button type="button" class="btn btn-sm btn-outline-primary" data-days="60">60 Days</button>

                </div>

                </div>

            </div>

            {{-- Payment sub-tabs for whichever main tab is selected. --}}
            <ul class="nav nav-pills mb-3" id="invoicePaymentTabs">

                <li class="nav-item">
                    <a class="nav-link" href="javascript:void(0)" data-payment="all">All</a>
                </li>

                <li class="nav-item">
                    <a class="nav-link" href="javascript:void(0)" data-payment="complete">Payment Complete</a>
                </li>

                <li class="nav-item">
                    <a class="nav-link active" href="javascript:void(0)" data-payment="due">Payment Due (All)</a>
                </li>

                <li class="nav-item">
                    <a class="nav-link" href="javascript:void(0)" data-payment="partial">Partially Cancelled</a>
                </li>

            </ul>

            <div class="text-muted mb-2" style="font-size:11px;">
                <span id="invoiceDaysText">Showing invoices from the last <span id="invoiceDaysLabel">3</span> day(s), including today.</span>
            </div>

            <div class="table-responsive">

                <table class="table table-bordered align-middle"
                       id="invoiceTable">

                    <colgroup>
                        <col style="width: 115px;">
                        <col style="width: 110px;">
                        <col style="width: 180px;">
                        <col style="width: 85px;">
                        <col style="width: 85px;">
                        <col style="width: 75px;">
                        <col style="width: 75px;">
                        <col style="width: 75px;">
                        <col style="width: 75px;">
                        <col style="width: 75px;">
                        <col style="width: 85px;">
                        <col style="width: 80px;">
                        <col style="width: 205px;">
                    </colgroup>

                    <thead class="table-light">

                        <tr>

                            <th>Invoice No.</th>

                            <th>Patient ID</th>

                            <th>Patient Name</th>

                           

                           <th>Invoice Date</th>
                            <th>Test Date</th>

                            <th>Total</th>

                            <th>Discount</th>

                            <th>Paid</th>
                            <th>Due</th>
                            <th>Paid to Doctor</th>
                           
                            <th>Status</th>
                            <th>WA</th>
                            <th>Action</th>

                        </tr>

                    </thead>

                    <tbody>

                    </tbody>

                </table>

                {{-- Partially Cancelled tab: shown instead of #invoiceTable. --}}
                <table class="table table-bordered align-middle d-none"
                       id="partialCancelTable">

                    <thead class="table-light">
                        <tr>
                            <th>Old Invoice No.</th>
                            <th>New Invoice No.</th>
                            <th>Patient</th>
                            <th>Cancelled Item(s)</th>
                            <th class="text-end">Cancelled Value</th>
                            <th class="text-end">New Total</th>
                            <th class="text-end">Paid</th>
                            <th class="text-end">Refund</th>
                            <th class="text-end">Due</th>
                            <th>Status</th>
                            <th>Cancelled On / By</th>
                            <th>Print</th>
                        </tr>
                    </thead>

                    <tbody></tbody>

                </table>

            </div>

        </div>

    </div>

</div>

@endsection

@section('script')

<script>window.isAdminUser = @json(auth()->user()->role === 'Admin');</script>

<script src="{{ URL::asset('build/libs/sweetalert2/sweetalert2.min.js') }}"></script>

<script src="https://code.jquery.com/jquery-3.7.1.min.js"></script>

<script src="https://cdn.datatables.net/1.13.6/js/jquery.dataTables.min.js"></script>

<script src="https://cdn.datatables.net/1.13.6/js/dataTables.bootstrap5.min.js"></script>

<script src="{{ URL::asset('build/js/pages/apps-diagnostic-invoice.init.js') }}?v={{ filemtime(public_path('build/js/pages/apps-diagnostic-invoice.init.js')) }}"></script>

@endsection
