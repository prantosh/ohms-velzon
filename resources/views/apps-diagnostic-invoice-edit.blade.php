@extends('layouts.master')

@section('title')
Pay Rest Payment
@endsection

@section('css')

<link href="{{ URL::asset('build/libs/sweetalert2/sweetalert2.min.css') }}"
      rel="stylesheet">

@endsection

@section('content')

<div class="container-fluid">

<form id="invoiceForm">

@csrf

<input
    type="hidden"
    id="invoice_id"
    name="invoice_id"
    value="{{ $invoice->id }}">
<input
    type="hidden"
    id="payment_edit_count"
    value="{{ $invoice->payment_edit_count }}">
<div class="card">

    <div class="card-header">

        <h4 class="card-title">

            Pay Rest Payment

        </h4>

    </div>

    <div class="card-body">

        <div class="row">

            <div class="col-md-3 mb-3">

                <label>

                    Invoice No

                </label>

                <input
                    type="text"
                    class="form-control"
                    value="{{ $invoice->invoice_no }}"
                    readonly>

            </div>

            <div class="col-md-3 mb-3">

                <label>

                    Invoice Date

                </label>

                <input
                    type="text"
                    id="invoice_date"
                    class="form-control"
                    value="{{ $invoice->invoice_date ? \Carbon\Carbon::parse($invoice->invoice_date)->format('d-m-Y') : '' }}"
                    readonly>

            </div>
            <div class="col-md-3 mb-3">

                <label>Test Date</label>

                <input
                    type="text"
                    id="test_date"
                    class="form-control"
                    value="{{ $invoice->test_date ? \Carbon\Carbon::parse($invoice->test_date)->format('d-m-Y') : '' }}"
                    readonly>

            </div>
            <div class="col-md-3 mb-3">

                <label>

                    Patient ID

                </label>

                <input
                    type="text"
                    id="patient_id"
                    class="form-control"
                    value="{{ $invoice->patient_id }}"
                    readonly>

            </div>

            <div class="col-md-3 mb-3">

                <label>

                    Patient Name

                </label>

                <input
                    type="text"
                    id="patient_name"
                    class="form-control"
                    value="{{ $invoice->patient_name }}"
                    readonly>

            </div>

            <div class="col-md-2 mb-3">

                <label>

                    Age

                </label>

                <input
                    type="text"
                    id="patient_age"
                    class="form-control"
                    value="{{ $invoice->patient_age }}"
                    readonly>

            </div>

            <div class="col-md-2 mb-3">

                <label>

                    Gender

                </label>

                <select
                    id="patient_gender"
                    class="form-select"
                    disabled>

                    <option value="Male"
                    {{ $invoice->patient_gender=='Male' ? 'selected' : '' }}>

                        Male

                    </option>

                    <option value="Female"
                    {{ $invoice->patient_gender=='Female' ? 'selected' : '' }}>

                        Female

                    </option>

                    <option value="Other"
                    {{ $invoice->patient_gender=='Other' ? 'selected' : '' }}>

                        Other

                    </option>

                </select>

            </div>

            <div class="col-md-4 mb-3">

                <label>

                    Mobile No

                </label>

                <input
                    type="text"
                    id="patient_mobile_no"
                    class="form-control"
                    value="{{ $invoice->patient_mobile_no }}"
                    readonly>

            </div>
            <div class="col-md-4 mb-3">

                <label>
                    Referred Doctor
                </label>

                <input
                    type="text"
                    id="referred_doctor"
                    class="form-control"
                    value="{{ $invoice->referred_doctor }}"
                    readonly>

            </div>
        </div>

    </div>

</div>

<!-- TEST DETAILS -->

<div class="card">

    

    <div class="card-body">

        <div class="table-responsive">

            {{--
                Two-row-per-item layout, wider Test/Doctor columns --
                NON_PATHOLOGY only. Pathology invoices keep the original
                single-row-per-item table below unchanged, since that
                dashboard wasn't the one reported as cramped.
            --}}
            @if($invoice->invoice_category === 'NON_PATHOLOGY')

            <table
                class="table table-bordered"
                id="testTable">

                <thead>

                <tr>

                    <th style="width:12%;">Category</th>

                    <th style="width:26%;">Test</th>

                    <th style="width:8%;">Rate</th>

                    <th style="width:8%;">Amount</th>
                    <th style="width:24%;">Doctor</th>
                    <th style="width:11%;">Doctor Payment</th>
                    <th style="width:11%;">Waive Doctor Payment</th>

                </tr>

                </thead>

                <tbody>

                @foreach($tests as $row)

                <tr>

                    <td>

                        <select
                            class="form-select category"
                            disabled>

                            <option value="">

                                Select

                            </option>

                            @foreach($categories as $cat)

                            <option
                                value="{{ $cat->item_code }}"
                                {{ $row->item_code==$cat->item_code ? 'selected':'' }}>

                                {{ $cat->item_name }}

                            </option>

                            @endforeach

                        </select>

                    </td>

                    <td>

                        <input
                            type="hidden"
                            class="item_code_sub"
                            value="{{ $row->item_code_sub }}">

                        <input
                            type="text"
                            class="form-control test_name"
                            value="{{ $row->item_description }}"
                            readonly>

                    </td>

                    <td>

                        <input
                            type="number"
                            class="form-control rate"
                            value="{{ $row->rate }}"
                               readonly>

                    </td>

                    <td>

                        <input
                            type="number"
                            class="form-control amount"
                            value="{{ $row->amount }}"
                            readonly>

                    </td>

                    <td>
                        @if($row->doctor_id && $invoice->due_amount > 0 && !$row->doctor_payment_waived && ($row->doctor_payment_waived_amount ?? 0) <= 0)
                            {{--
                                Doctor replacement, for any line that carries
                                a performing doctor, offered right
                                at final/due payment collection -- the
                                originally selected doctor may not be the
                                one who actually performs the test. Options
                                beyond the current doctor are filled in by
                                JS from the same doctor-payments endpoint
                                used at invoice creation
                                (loadDoctorReplacementOptions()); the
                                select's name always submits whichever
                                doctor is currently chosen, changed or not --
                                the server treats "same as before" as a
                                no-op.
                            --}}
                            <select
                                class="form-select form-select-sm changeDoctorSelect"
                                name="doctor_replacements[{{ $row->id }}]"
                                data-item-code-sub="{{ $row->item_code_sub }}"
                                data-current-doctor-id="{{ $row->doctor_id }}">
                                <option value="{{ $row->doctor_id }}" data-payment="{{ $row->payment_value }}" selected>
                                    {{ $row->doctor_id ? $row->doctor_name : '-' }} (current)
                                </option>
                            </select>
                        @else
                            {{ $row->doctor_id ? $row->doctor_name : '-' }}
                        @endif
                    </td>

                    <td>
                        @if($row->payment_value > 0)
                            @php
                                $rowWaivedAmt = (float) ($row->doctor_payment_waived_amount ?? 0);
                                $rowPartlyWaived = !$row->doctor_payment_waived && $rowWaivedAmt > 0;
                            @endphp
                            <input
                                type="text"
                                class="form-control rowDoctorPayment"
                                value="{{ number_format($rowPartlyWaived ? $row->payment_value - $rowWaivedAmt : $row->payment_value, 2) }}"
                                readonly>
                            @if($rowPartlyWaived)
                                <small class="text-muted">of {{ number_format($row->payment_value, 2) }} (waived {{ number_format($rowWaivedAmt, 2) }})</small>
                            @endif
                        @else
                            -
                        @endif
                    </td>

                    <td>
                        @if($row->doctor_id && $row->payment_value > 0)
                            @if($row->doctor_payment_waived)
                                <span class="badge bg-success">Waived</span>
                            @else
                                <div class="form-check">
                                    <input
                                        type="checkbox"
                                        class="form-check-input waiveLine"
                                        name="waive_lines[]"
                                        value="{{ $row->id }}"
                                        data-payment-value="{{ $row->payment_value - ($row->doctor_payment_waived_amount ?? 0) }}"
                                        id="waive_line_{{ $row->id }}">
                                    <label
                                        class="form-check-label small"
                                        for="waive_line_{{ $row->id }}">
                                        Waive {{ ($row->doctor_payment_waived_amount ?? 0) > 0 ? 'rest' : 'all' }}
                                    </label>
                                </div>
                                <input
                                    type="number"
                                    step="0.01"
                                    min="0"
                                    max="{{ max(0, $row->payment_value - ($row->doctor_payment_waived_amount ?? 0) - 0.01) }}"
                                    class="form-control form-control-sm mt-1 waivePartialLine"
                                    name="waive_partial[{{ $row->id }}]"
                                    data-payment-value="{{ $row->payment_value - ($row->doctor_payment_waived_amount ?? 0) }}"
                                    placeholder="Partial waive (Rs.)">
                                @if(($row->doctor_payment_waived_amount ?? 0) > 0)
                                    <span class="badge bg-info mt-1">Part waived {{ number_format($row->doctor_payment_waived_amount, 2) }}</span>
                                @endif
                            @endif
                        @else
                            -
                        @endif
                    </td>

                </tr>

                <tr>

                    <td colspan="7" class="py-2">

                        <div class="row g-2">

                            <div class="col-md-2">
                                <label class="small text-muted mb-0">Std. Disc %</label>
                                <input type="number"
                                       class="form-control form-control-sm standardDiscount"
                                       value="{{ $row->standard_discount }}"
                                       readonly>
                            </div>

                            <div class="col-md-2">
                                <label class="small text-muted mb-0">Addl. Disc %</label>
                                <input type="number"
                                       class="form-control form-control-sm additionalDiscountPercent"
                                       value="{{ $row->additional_discount_percent }}"
                                       readonly>
                            </div>

                            <div class="col-md-2">
                                <label class="small text-muted mb-0">Addl. Amt</label>
                                <input type="number"
                                       class="form-control form-control-sm additionalDiscountAmount"
                                       value="{{ $row->additional_discount_amount }}"
                                       readonly>
                            </div>

                            <div class="col-md-2">
                                <label class="small text-muted mb-0">Approved By</label>
                                <input type="text"
                                       class="form-control form-control-sm"
                                       value="{{ $row->discount_approved_by }}"
                                       readonly>
                            </div>

                            <div class="col-md-4">
                                <label class="small text-muted mb-0">Remarks</label>
                                <input
                                    type="text"
                                    class="form-control form-control-sm remarksRow"
                                    value="{{ $row->remarks }}"
                                    readonly>
                            </div>

                        </div>

                    </td>

                </tr>

                @endforeach

                </tbody>

            </table>

            @else

            <table
                class="table table-bordered"
                id="testTable">

                <thead>

                <tr>

                    <th>Category</th>

                    <th>Test</th>

                    <th>Rate</th>

                    <th>Std. Disc %</th>
                    <th>Addl. Disc %</th>
                    <th>Addl. Amt</th>
                    <th>Approved By</th>
                    <th>Amount</th>
                    <th>Remarks</th>
                    <th>Doctor</th>
                    <th>Doctor Payment</th>
                    <th>Waive Doctor Payment</th>

                </tr>

                </thead>

                <tbody>

                @foreach($tests as $row)

                <tr>

                    <td>

                        <select
                            class="form-select category"
                            disabled>

                            <option value="">

                                Select

                            </option>

                            @foreach($categories as $cat)

                            <option
                                value="{{ $cat->item_code }}"
                                {{ $row->item_code==$cat->item_code ? 'selected':'' }}>

                                {{ $cat->item_name }}

                            </option>

                            @endforeach

                        </select>

                    </td>

                    <td>

                        <input
                            type="hidden"
                            class="item_code_sub"
                            value="{{ $row->item_code_sub }}">

                        <input
                            type="text"
                            class="form-control test_name"
                            value="{{ $row->item_description }}"
                            readonly>

                    </td>

                    <td>

                        <input
                            type="number"
                            class="form-control rate"
                            value="{{ $row->rate }}"
                               readonly>

                    </td>

                    <td>
                        <input type="number"
                               class="form-control standardDiscount"
                               value="{{ $row->standard_discount }}"
                               readonly>
                    </td>

                    <td>
                        <input type="number"
                               class="form-control additionalDiscountPercent"
                               value="{{ $row->additional_discount_percent }}"
                               readonly>
                    </td>

                    <td>
                        <input type="number"
                               class="form-control additionalDiscountAmount"
                               value="{{ $row->additional_discount_amount }}"
                               readonly>
                    </td>

                    <td>
                        <input type="text"
                               class="form-control"
                               value="{{ $row->discount_approved_by }}"
                               readonly>
                    </td>

                    <td>

                        <input
                            type="number"
                            class="form-control amount"
                            value="{{ $row->amount }}"
                            readonly>

                    </td>

                    <td>

                        <input
                            type="text"
                            class="form-control remarksRow"
                            value="{{ $row->remarks }}"
                               readonly>

                    </td>

                    <td>
                        @if($row->doctor_id && $invoice->due_amount > 0 && !$row->doctor_payment_waived && ($row->doctor_payment_waived_amount ?? 0) <= 0)
                            <select
                                class="form-select form-select-sm changeDoctorSelect"
                                name="doctor_replacements[{{ $row->id }}]"
                                data-item-code-sub="{{ $row->item_code_sub }}"
                                data-current-doctor-id="{{ $row->doctor_id }}">
                                <option value="{{ $row->doctor_id }}" data-payment="{{ $row->payment_value }}" selected>
                                    {{ $row->doctor_id ? $row->doctor_name : '-' }} (current)
                                </option>
                            </select>
                        @else
                            {{ $row->doctor_id ? $row->doctor_name : '-' }}
                        @endif
                    </td>

                    <td>
                        @if($row->payment_value > 0)
                            @php
                                $rowWaivedAmt = (float) ($row->doctor_payment_waived_amount ?? 0);
                                $rowPartlyWaived = !$row->doctor_payment_waived && $rowWaivedAmt > 0;
                            @endphp
                            <input
                                type="text"
                                class="form-control rowDoctorPayment"
                                value="{{ number_format($rowPartlyWaived ? $row->payment_value - $rowWaivedAmt : $row->payment_value, 2) }}"
                                readonly>
                            @if($rowPartlyWaived)
                                <small class="text-muted">of {{ number_format($row->payment_value, 2) }} (waived {{ number_format($rowWaivedAmt, 2) }})</small>
                            @endif
                        @else
                            -
                        @endif
                    </td>

                    <td>
                        @if($row->doctor_id && $row->payment_value > 0)
                            @if($row->doctor_payment_waived)
                                <span class="badge bg-success">Waived</span>
                            @else
                                <div class="form-check">
                                    <input
                                        type="checkbox"
                                        class="form-check-input waiveLine"
                                        name="waive_lines[]"
                                        value="{{ $row->id }}"
                                        data-payment-value="{{ $row->payment_value - ($row->doctor_payment_waived_amount ?? 0) }}"
                                        id="waive_line_{{ $row->id }}">
                                    <label
                                        class="form-check-label small"
                                        for="waive_line_{{ $row->id }}">
                                        Waive {{ ($row->doctor_payment_waived_amount ?? 0) > 0 ? 'rest' : 'all' }}
                                    </label>
                                </div>
                                <input
                                    type="number"
                                    step="0.01"
                                    min="0"
                                    max="{{ max(0, $row->payment_value - ($row->doctor_payment_waived_amount ?? 0) - 0.01) }}"
                                    class="form-control form-control-sm mt-1 waivePartialLine"
                                    name="waive_partial[{{ $row->id }}]"
                                    data-payment-value="{{ $row->payment_value - ($row->doctor_payment_waived_amount ?? 0) }}"
                                    placeholder="Partial waive (Rs.)">
                                @if(($row->doctor_payment_waived_amount ?? 0) > 0)
                                    <span class="badge bg-info mt-1">Part waived {{ number_format($row->doctor_payment_waived_amount, 2) }}</span>
                                @endif
                            @endif
                        @else
                            -
                        @endif
                    </td>

                </tr>

                @endforeach

                </tbody>

            </table>

            @endif

        </div>

    </div>

</div>

<!-- PAYMENT -->

<div class="card">

    <div class="card-header">

        <h4 class="card-title">

            Payment Details

        </h4>

    </div>

    <div class="card-body">

        <div class="row">

            <div class="col-md-3 mb-3">

                <label>

                    Total Amount

                </label>

                <input
                    type="number"
                    id="total_amount"
                    class="form-control"
                    value="{{ $invoice->total_amount }}"
                    readonly>

            </div>

            <div class="col-md-3 mb-3">

                <label>

                    Discount

                </label>

                <input
                    type="number"
                    id="discount"
                    class="form-control"
                    value="{{ $invoice->discount }}"
                    readonly>

            </div>

            <div class="col-md-3 mb-3">

                <label>

                    Total Paid Amount

                </label>

                <input
                    type="number"
                    id="paid_amount"
                    class="form-control"
                    value="{{ $invoice->paid_amount }}"
                    readonly>

            </div>

            <div class="col-md-3 mb-3">

                <label>

                    Due Amount

                </label>

                <input
                    type="number"
                    id="due_amount"
                    class="form-control"
                    value="{{ $invoice->due_amount }}"
                    readonly>

                @if(auth()->user()->role === 'Admin' && $invoice->paid_amount > 0 && $invoice->cancelled !== 'Y')
                <button
                    type="button"
                    id="markPaymentFailedBtn"
                    class="btn btn-sm btn-soft-danger mt-1"
                    data-id="{{ $invoice->id }}">
                    Mark Payment Failed
                </button>
                @endif

            </div>

            <div class="col-md-3 mb-3">

                <label>

                    Amount Paid against Due Amount

                </label>

               <input
                    type="number"
                    name="additional_paid_amount"
                    id="additional_paid_amount"
                    class="form-control">

            </div>

            <div class="col-md-3 mb-3">

                <label>

                    Payment Mode

                </label>

                <select
                    id="payment_mode"
                    name="payment_mode"
                    class="form-select">

                    {{--
                        Deliberately NOT pre-selected from $invoice->payment_mode --
                        that column only ever holds whichever payment (initial,
                        phase 1, or phase 2) was collected LAST, so pre-filling
                        this due-payment form from it silently carried the
                        previous phase's mode forward even when staff was
                        actually collecting a different one this time (e.g. an
                        initial online payment made every later cash phase
                        payment save as "non-cash" unless someone happened to
                        notice and change the dropdown). Cash is just the first
                        listed option, same neutral default as the create form.
                    --}}

                    <option value="Cash">
                        Cash
                    </option>

                    <option value="Card">
                        Card
                    </option>

                    <option value="UPI">
                        UPI
                    </option>

                </select>

            </div>

            <div class="col-md-3 mb-3" id="payment_reference-wrap" style="display:none;">

                <label>
                    Reference
                </label>

                <input type="text"
                       id="payment_reference"
                       name="payment_reference"
                       class="form-control"
                       maxlength="4"
                       inputmode="numeric"
                       pattern="\d{4}"
                       placeholder="4-digit code">

            </div>

            <div class="col-md-3 mb-3">

                <label>

                    Status

                </label>

                <select
                    id="invoice_status"
                    class="form-select"
                    disabled>

                    <option value="Paid"
                    {{ $invoice->status=='Paid' ? 'selected':'' }}>

                        Paid

                    </option>

                    <option value="Partial"
                    {{ $invoice->status=='Partial' ? 'selected':'' }}>

                        Partial

                    </option>

                    <option value="Due"
                    {{ $invoice->status=='Due' ? 'selected':'' }}>

                        Due

                    </option>

                </select>

            </div>

            <div class="col-md-6 mb-3">

                <label>

                    Remarks

                </label>

                <textarea
                    id="remarks"
                    name="remarks"
                    class="form-control">{{ $invoice->remarks }}</textarea>

            </div>

        </div>
        <div class="row">

    <div class="col-md-3">

        <label>1st Due Payment</label>

        <input
            type="text"
            class="form-control"
            value="{{ $invoice->paid_amount_1 }}"
            readonly>

    </div>

    <div class="col-md-3">

        <label>1st Payment Date</label>

        <input
            type="text"
            class="form-control"
            value="{{ $invoice->paid_date_1 }}"
            readonly>

    </div>

    <div class="col-md-3">

        <label>2nd Due Payment</label>

        <input
            type="text"
            class="form-control"
            value="{{ $invoice->paid_amount_2 }}"
            readonly>

    </div>

    <div class="col-md-3">

        <label>2nd Payment Date</label>

        <input
            type="text"
            class="form-control"
            value="{{ $invoice->paid_date_2 }}"
            readonly>

    </div>

</div>

    </div>

</div>

<div class="text-end mb-5">

    <a href="{{ url('/diagnostic-invoice') }}"
       class="btn btn-secondary">

        Back

    </a>

    <button
        type="submit"
        class="btn btn-success">

        Collect Due Payment

    </button>

</div>

</form>

</div>

<!-- CONFIRM DUE PAYMENT OFFCANVAS -->

<div class="offcanvas offcanvas-end"
     tabindex="-1"
     id="confirmDuePaymentOffcanvas"
     style="width: 450px;">

    <div class="offcanvas-header border-bottom">

        <h5 class="offcanvas-title">Confirm Payment Details</h5>

        <button type="button" class="btn-close" data-bs-dismiss="offcanvas"></button>

    </div>

    <div class="offcanvas-body">

        <table class="table table-sm table-bordered mb-4">

            <tbody>

                <tr><th width="45%">Invoice No</th><td id="review-due-invoice_no">{{ $invoice->invoice_no }}</td></tr>
                <tr><th>Patient Name</th><td id="review-due-patient_name">{{ $invoice->patient_name }}</td></tr>
                <tr><th>Due Amount</th><td id="review-due-due_amount"></td></tr>
                <tr><th>Amount Being Paid Now</th><td id="review-due-additional_paid_amount"></td></tr>
                <tr><th>Payment Mode</th><td id="review-due-payment_mode"></td></tr>
                <tr><th>Remarks</th><td id="review-due-remarks"></td></tr>

            </tbody>

        </table>

        <div class="d-flex gap-2">

            <button type="button" class="btn btn-light w-50" id="btnBackToEditDuePayment">
                Back &amp; Edit
            </button>

            <button type="button" class="btn btn-success w-50" id="btnConfirmDuePayment">
                <i class="ri-checkbox-circle-line"></i>
                Confirm &amp; Collect
            </button>

        </div>

    </div>

</div>

@endsection

@section('script')

<script>

window.editMode = true;

window.allowPaymentReentry = @json($allowPaymentReentry ?? false);

window.invoiceId =
    "{{ $invoice->id }}";

    window.isPathology =
    "{{ $invoice->invoice_category }}" === "PATHOLOGY";

window.categoryOptions = `

<option value="">
Select
</option>

@foreach($categories as $cat)

<option value="{{ $cat->item_code }}">

{{ $cat->item_name }}

</option>

@endforeach

`;

</script>

<script src="https://code.jquery.com/jquery-3.7.1.min.js"></script>

<script src="{{ URL::asset('build/libs/sweetalert2/sweetalert2.min.js') }}"></script>

<script src="{{ URL::asset('build/js/pages/apps-diagnostic-invoice.init.js') }}?v={{ filemtime(public_path('build/js/pages/apps-diagnostic-invoice.init.js')) }}"></script>


@endsection
