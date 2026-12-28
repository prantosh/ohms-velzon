/*
|--------------------------------------------------------------------------
| GLOBALS
|--------------------------------------------------------------------------
*/
let rowIndex = 0;
window.isSeniorCitizen = false;
window.isEmployeeMember = false;
window.isInHousePatient = false;

/*
| Amount fields must not be changed by the arrow keys or mouse wheel.
*/
document.addEventListener('keydown', function (e) {
    if ((e.key === 'ArrowUp' || e.key === 'ArrowDown') &&
        e.target && e.target.matches && e.target.matches('input[type="number"]')) {
        e.preventDefault();
    }
}, true);
document.addEventListener('wheel', function (e) {
    var t = e.target;
    if (t && t.matches && t.matches('input[type="number"]') && document.activeElement === t) {
        t.blur();
    }
}, { capture: true, passive: true });

function escapeHtml(value) {
    if (value === null || value === undefined) return '';
    return String(value)
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#39;');
}

// The Reference field (last 4 digits of a card, or a UPI ref) only makes
// sense for a non-cash payment -- shown for Card/UPI, hidden and cleared
// for Cash so a stale value never gets submitted alongside a Cash payment.
function togglePaymentReferenceField() {
    let mode = $('#payment_mode').val();
    let show = mode === 'Card' || mode === 'UPI';

    $('#payment_reference-wrap').toggle(show);

    if (!show) {
        $('#payment_reference').val('');
    }
}

$(document).on('change', '#payment_mode', togglePaymentReferenceField);
$(function () { togglePaymentReferenceField(); });

// Populated per-category by the .category change handler; reused for
// client-side test-package expansion without extra AJAX round-trips.
let testsByCategory = {};
let testDataByCode = {};

// Every percent-based discount (Standard Discount %, Additional Discount %)
// is rounded to the nearest multiple of 10 once converted to a currency
// amount, independently of any other discount on the same line -- e.g. a
// 20% discount on a rate of 80 is 16, rounded to 20.
function roundToNearestTen(value) {
    return Math.round(value / 10) * 10;
}
/*
|--------------------------------------------------------------------------
| PAGE LOAD
|--------------------------------------------------------------------------
*/

$(document).ready(function () {
    $('#addRow').prop('disabled', true);
    disableInvoiceSection();

    if ($("#invoiceTable").length) {

        applyInvoicePaymentMode();

        loadInvoices();
    }

    $(document).on(
        "click",
        "#invoiceCategoryTabs .nav-link",
        function () {

            $("#invoiceCategoryTabs .nav-link").removeClass("active");

            $(this).addClass("active");

            currentInvoiceCategory = $(this).data("category");

            loadInvoices();
        }
    );

    $(document).on(
        "click",
        "#invoicePaymentTabs .nav-link",
        function () {

            $("#invoicePaymentTabs .nav-link").removeClass("active");

            $(this).addClass("active");

            currentInvoicePayment = $(this).data("payment");

            applyInvoicePaymentMode();

            loadInvoices();
        }
    );

    // PDF of exactly what the list is showing: category + payment sub-tab +
    // day range + the DataTables search box text.
    $(document).on("click", "#invoiceListPdfBtn", function () {

        let search = $.fn.DataTable.isDataTable('#invoiceTable')
            ? $('#invoiceTable').DataTable().search()
            : '';

        let qs = $.param({
            category: currentInvoiceCategory,
            payment: 'due',
            search: search
        });

        window.open('/diagnostic-invoice/list-pdf?' + qs, '_blank');
    });

    $(document).on(
        "click",
        "#invoiceDaysFilter button",
        function () {

            $("#invoiceDaysFilter button")
                .removeClass("btn-primary")
                .addClass("btn-outline-primary");

            $(this)
                .removeClass("btn-outline-primary")
                .addClass("btn-primary");

            currentInvoiceDays = parseInt($(this).data("days")) || 3;

            $("#invoiceDaysLabel").text(currentInvoiceDays);

            loadInvoices();
        }
    );

    if ($("#invoiceForm").length) {

        if (
            window.editMode !== true &&
            $("#testTable tbody tr").length === 0
        ) {
            addTestRow();
            setTimeout(function () {

                $('#testTable tbody tr.mainRow:last .category')
                    .css('pointer-events', 'auto')
                    .removeClass('bg-light');

            }, 100);
        }

        calculateTotal();
    }
});

/*
|--------------------------------------------------------------------------
| LIST PAGE
|--------------------------------------------------------------------------
*/

let currentInvoiceCategory = 'PATHOLOGY';
// Matches the sub-tab that is active on load (Payment Due).
let currentInvoicePayment = 'due';
let currentInvoiceDays = 3;

// Payment Due ignores the day range (it lists every due record), so the day
// buttons are disabled and the day-range caption is hidden while it is selected.
function applyInvoicePaymentMode() {

    const allRecords = currentInvoicePayment === 'due';

    $("#invoiceDaysFilter button").prop("disabled", allRecords);
    $("#invoiceDaysText").toggleClass("d-none", allRecords);

    // PDF print is available for Payment Due only.
    $("#invoiceListPdfBtn").toggleClass("d-none", !allRecords);
}

// Partially Cancelled tab: Modified Invoices with the old invoice number,
// the cancelled items and the refund. Uses its own table; only the NEW
// (modified) invoice gets a print button.
function loadPartialCancelled() {

    if ($.fn.DataTable.isDataTable('#invoiceTable')) {
        $('#invoiceTable').DataTable().destroy();
    }

    if ($.fn.DataTable.isDataTable('#partialCancelTable')) {
        $('#partialCancelTable').DataTable().destroy();
    }

    $('#invoiceTable').addClass('d-none');
    $('#partialCancelTable').removeClass('d-none');

    $('#partialCancelTable tbody').html(`
        <tr>
            <td colspan="12" class="text-center py-5">
                <div class="spinner-border text-primary" role="status" style="width: 2rem; height: 2rem;"></div>
                <div class="mt-2 fw-semibold">Loading partially cancelled invoices...</div>
            </td>
        </tr>
    `);

    $.ajax({
        url: "/diagnostic-invoice/list",
        type: "GET",
        data: {
            category: currentInvoiceCategory,
            payment: 'partial',
            days: currentInvoiceDays
        },
        success: function (response) {

            // a newer tab click may have replaced this request
            if (currentInvoicePayment !== 'partial') {
                return;
            }

            if ($.fn.DataTable.isDataTable('#partialCancelTable')) {
                $('#partialCancelTable').DataTable().destroy();
            }

            let rows = '';

            $.each(response.data, function (i, row) {

                const items = (row.cancelled_items || [])
                    .map(function (d) { return '<div>' + escapeHtml(d) + '</div>'; })
                    .join('');

                const statusBadge = row.cancelled === 'Y'
                    ? '<span class="badge bg-danger">Cancelled</span>'
                    : row.status === 'Paid'
                        ? '<span class="badge bg-success">Paid</span>'
                        : row.status === 'Partial'
                            ? '<span class="badge bg-warning text-dark">Partial</span>'
                            : '<span class="badge bg-info text-dark">' + escapeHtml(row.status ?? '') + '</span>';

                rows += `
                    <tr>
                        <td>${escapeHtml(row.old_invoice_no ?? '')}</td>
                        <td><b>${escapeHtml(row.invoice_no ?? '')}</b></td>
                        <td>${escapeHtml(row.patient_name ?? '')}<div class="text-muted small">${escapeHtml(row.patient_id ?? '')}</div></td>
                        <td>${items}</td>
                        <td class="text-end">${Number(row.cancelled_value ?? 0).toFixed(2)}</td>
                        <td class="text-end">${row.total_amount ?? 0}</td>
                        <td class="text-end">${row.paid_amount ?? 0}</td>
                        <td class="text-end">${Number(row.refund_given ?? 0).toFixed(2)}</td>
                        <td class="text-end">${row.due_amount ?? 0}</td>
                        <td>${statusBadge}</td>
                        <td>${escapeHtml(row.cancelled_on ?? '')}<div class="text-muted small">${escapeHtml(row.cancelled_by_name ?? '')}</div></td>
                        <td>
                            <a href="/diagnostic-invoice/print/${row.id}" target="_blank"
                               class="btn btn-info btn-sm" title="Print Modified Invoice ${escapeHtml(row.invoice_no ?? '')}">
                                <i class="ri-printer-line"></i>
                            </a>
                        </td>
                    </tr>`;
            });

            $('#partialCancelTable tbody').html(rows);

            $('#partialCancelTable').DataTable({
                responsive: true,
                ordering: false
            });
        },
        error: function () {
            $('#partialCancelTable tbody').html(`
                <tr>
                    <td colspan="12" class="text-center py-5 text-danger">
                        Unable to load partially cancelled invoices. Please try again.
                    </td>
                </tr>
            `);
        }
    });
}

function loadInvoices() {

    if (currentInvoicePayment === 'partial') {
        loadPartialCancelled();
        return;
    }

    if ($.fn.DataTable.isDataTable('#partialCancelTable')) {
        $('#partialCancelTable').DataTable().destroy();
    }

    $('#partialCancelTable').addClass('d-none');
    $('#invoiceTable').removeClass('d-none');

    // Switching tabs/day-filter re-fetches the whole list, which can take
    // a moment -- without this the table just sits on the PREVIOUS
    // category's rows until the new ones arrive, which reads as the click
    // having done nothing.
    if ($.fn.DataTable.isDataTable('#invoiceTable')) {

        $('#invoiceTable')
            .DataTable()
            .destroy();
    }

    $("#invoiceTable tbody").html(`
        <tr>
            <td colspan="13" class="text-center py-5">
                <div class="spinner-border text-primary" role="status" style="width: 2rem; height: 2rem;"></div>
                <div class="mt-2 fw-semibold">Loading invoices, please wait...</div>
            </td>
        </tr>
    `);

    $.ajax({

        url: "/diagnostic-invoice/list",

        type: "GET",

        data: {
            category: currentInvoiceCategory,
            payment: currentInvoicePayment,
            days: currentInvoiceDays
        },

        success: function (response) {
            if ($.fn.DataTable.isDataTable('#invoiceTable')) {

                $('#invoiceTable')
                    .DataTable()
                    .destroy();
            }

            $("#invoiceTable tbody").html('');

            $.each(
                response.data,
                function (i, row) {

                    let action = '';

                    if (row.cancelled === 'Y') {

                        action =
                            `<span class="badge bg-danger">
                            Cancelled
                        </span>`;
                    }
                    else {

                        action = `

                                <a href="${row.status === 'Paid' ? '#' : '/diagnostic-invoice/edit/' + row.id}"
                                   class="btn btn-warning btn-sm ${row.status === 'Paid' ? 'disabled' : ''}"
                                   title="${row.status === 'Paid' ? 'Paid Invoice Cannot Be Edited' : 'Pay Rest Payment'}">

                                   <i class="ri-edit-line"></i>

                                </a>

                                ${row.can_edit_patient_name ? `
                                <button
                                    class="btn btn-dark btn-sm editPatientNameBtn"
                                    data-id="${row.id}"
                                    data-current-name="${escapeHtml(row.patient_name ?? '')}"
                                    title="Fix Patient Name (typo correction)">
                                    <i class="ri-user-settings-line"></i>
                                </button>
                                ` : ''}

                                ${row.discount_edit_open ? `
                                <button
                                    class="btn btn-primary btn-sm editDiscountBtn"
                                    data-id="${row.id}"
                                    title="Add / Modify Discount">
                                    <i class="ri-percent-line"></i>
                                </button>
                                ` : ''}

                                ${window.isAdminUser && row.can_grant_discount_edit ? `
                                <button
                                    class="btn btn-secondary btn-sm grantDiscountBtn"
                                    data-id="${row.id}"
                                    data-invoice="${escapeHtml(row.invoice_no ?? '')}"
                                    title="Allow discount to be added / modified">
                                    <i class="ri-lock-unlock-line"></i>
                                </button>
                                ` : ''}

                                <a
                                    href="/diagnostic-invoice/print/${row.id}"
                                    target="_blank"
                                    class="btn btn-info btn-sm">

                                    <i class="ri-printer-line"></i>

                                </a>
                                <button
                                    class="btn btn-success btn-sm resendWhatsapp"
                                    data-id="${row.id}">
                                    <i class="ri-whatsapp-line"></i>
                                </button>
                                <button
                                    class="btn btn-danger btn-sm deleteBtn"
                                    data-id="${row.id}"
                                    data-invoice="${row.invoice_no}"
                                    data-patient="${row.patient_name}"
                                    data-refund="${row.paid_amount}">

                                    <i class="ri-delete-bin-line"></i>

                                </button>
                                `;
                    }

                    $("#invoiceTable tbody")
                        .append(`

                    <tr>

                        <td>${row.invoice_no ?? ''}</td>

                        <td>${row.patient_id ?? ''}</td>

                        <td>${row.patient_name ?? ''}</td>

                       

                        <td>${row.invoice_date ?? ''}</td>
                        <td>${row.test_date ?? ''}</td>

                        <td class="text-end">${row.total_amount ?? 0}</td>

                        <td class="text-end">${row.discount ?? 0}</td>

                        <td class="text-end">${row.paid_amount ?? 0}</td>

                        <td class="text-end">${row.due_amount ?? 0}</td>

                        <td class="text-end">${row.doctor_payment_amount ?? 0}</td>
                        

<td>

                        
    ${
                        row.cancelled === 'Y'
                            ? '<span class="badge bg-danger">Cancelled</span>'
                            : row.status === 'Paid'
                                ? '<span class="badge bg-success">Paid</span>'
                                : row.status === 'Partial'
                                    ? '<span class="badge bg-warning text-dark">Partial</span>'
                                    : row.status === 'Due'
                                        ? '<span class="badge bg-info text-dark">Due</span>'
                                        : `<span class="badge bg-secondary">${row.status ?? ''}</span>`
    }
</td>
<td>
                        ${
                        row.whatsapp_status === 'SENT'
                            ? '<span class="badge bg-success">Sent</span>'
                            : row.whatsapp_status === 'FAILED'
                                ? '<span class="badge bg-danger">Failed</span>'
                                : '<span class="badge bg-secondary">Pending</span>'
                        }
                        </td>

                        <td class="invoice-action-cell">${action}</td>

                    </tr>
                    `);
                });

            $('#invoiceTable')
                .DataTable({
                    responsive: true,
                    ordering: false
                });
        },

        error: function () {

            $("#invoiceTable tbody").html(`
                <tr>
                    <td colspan="13" class="text-center py-5 text-danger">
                        Unable to load invoices. Please try again.
                    </td>
                </tr>
            `);
        }
    });
}

function loadPatientDoctorVisits(patientId) {

    $.get(
        '/diagnostic-invoice/patient-doctor-visits/' +
        patientId,
        function (rows) {

            let ddl = $('#doctor_visit_id');

            ddl.html(
                '<option value="">Direct Referral / Walk In</option>'
            );

            $.each(rows, function (i, row) {

                ddl.append(
                    `<option
                        value="${row.id}"
                        data-doctor="${row.doctor_name ?? ''}">
                        ${row.invoice_no} - ${row.invoice_date_fmt} - ${row.doctor_name ?? ''}
                    </option>`
                );
            });
        }
    );
}
$(document).on(
    'click',
    '.editPatientNameBtn',
    function () {

        let id = $(this).data('id');
        let currentName = $(this).data('currentName');

        Swal.fire({
            icon: 'warning',
            title: 'Fix Patient Name',
            html: 'Correcting a typo made during invoice creation. This permanently updates the patient\'s master record.',
            input: 'text',
            inputValue: currentName,
            inputLabel: 'Corrected Patient Name',
            showCancelButton: true,
            confirmButtonText: 'Update',
            inputValidator: function (value) {
                if (!value || !value.trim()) return 'Patient name cannot be empty.';
            }
        }).then(function (result) {

            if (!result.isConfirmed || !result.value) return;

            $.ajax({

                url: '/test-report-dashboard/update-patient-name/' + id,

                type: 'POST',

                data: {
                    patient_name: result.value.trim(),
                    _token: $('meta[name="csrf-token"]').attr('content')
                },

                success: function (response) {

                    if (!response.status) {
                        Swal.fire({ icon: 'error', title: 'Error', text: response.message || 'Unable to update patient name.' });
                        return;
                    }

                    Swal.fire({ icon: 'success', title: 'Updated', text: 'Patient name has been updated.', timer: 1500, showConfirmButton: false });

                    loadInvoices();
                },

                error: function (xhr) {
                    Swal.fire({
                        icon: 'error',
                        title: 'Error',
                        text: xhr.responseJSON?.message || 'Unable to update patient name.'
                    });
                }
            });
        });
    }
);

// ---------------------------------------------------------------------------
// Post-report discount (see DiagnosticInvoiceController "POST-REPORT DISCOUNT
// EDITING"). Admin only UNLOCKS an invoice; once unlocked the list shows a
// discount icon and any user edits the per-item discounts there.
// ---------------------------------------------------------------------------
$(document).on('click', '.grantDiscountBtn', function () {

    let id = $(this).data('id');
    let invoiceNo = $(this).data('invoice');

    Swal.fire({
        icon: 'question',
        title: 'Allow discount change?',
        html: 'Lets a user add or modify the item-wise discount on <strong>' + invoiceNo +
            '</strong>, even though the report is already confirmed. You are not setting the discount; the user will. ' +
            'The permission is used up when they save.',
        input: 'textarea',
        inputLabel: 'Reason',
        inputPlaceholder: 'Why is a discount being allowed now?',
        inputValidator: (v) => (!v || !v.trim()) ? 'Please enter a reason.' : undefined,
        showCancelButton: true,
        confirmButtonText: 'Allow'
    }).then((result) => {

        if (!result.isConfirmed) {
            return;
        }

        $.post('/diagnostic-invoice/' + id + '/discount-permission', {
            _token: $('meta[name="csrf-token"]').attr('content'),
            reason: result.value
        }).done(function (r) {
            Swal.fire({ icon: 'success', title: 'Allowed', text: r.message, timer: 2200, showConfirmButton: false });
            loadInvoices();
        }).fail(function (xhr) {
            Swal.fire({ icon: 'error', title: 'Error', text: xhr.responseJSON?.message || 'Unable to allow discount change.' });
        });
    });
});

$(document).on('click', '.editDiscountBtn', function () {

    let id = $(this).data('id');
    let csrf = $('meta[name="csrf-token"]').attr('content');
    let fmt = (n) => (parseFloat(n) || 0).toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    let esc = (t) => $('<div>').text(t == null ? '' : t).html();
    let r10 = (v) => Math.round(v / 10) * 10;

    $.get('/diagnostic-invoice/' + id + '/discount-lines').done(function (info) {

        if (!info.lines.length) {
            Swal.fire({ icon: 'info', title: 'Nothing to discount', text: 'This invoice has no items whose discount can be changed.' });
            return;
        }

        // Same formula as DiagnosticInvoiceController::lineAmountFor().
        let netOf = function (l, pct, flat) {
            let std = r10(l.rate * l.standard_discount / 100);
            let add = r10(l.rate * pct / 100);
            let natural = r10(Math.max(0, l.rate - std - add - flat));
            return { natural: natural, amount: Math.max(0, natural - l.doctor_waived) };
        };

        let rowsHtml = info.lines.map(function (l) {
            return '<tr data-line="' + l.id + '">' +
                '<td class="text-start">' + esc(l.name) + '</td>' +
                '<td class="text-end">' + fmt(l.rate) + '</td>' +
                '<td class="text-end">' + fmt(l.standard_discount) + '%</td>' +
                '<td><input type="number" min="0" max="100" step="0.01" class="form-control form-control-sm ld-pct" value="' + l.additional_discount_percent + '"></td>' +
                '<td><input type="number" min="0" step="0.01" class="form-control form-control-sm ld-flat" value="' + l.additional_discount_amount + '"></td>' +
                '<td class="text-end ld-net">' + fmt(l.amount) + '</td>' +
                '</tr>';
        }).join('');

        let recalc = function () {
            let delta = 0, bad = false;
            $('#ld-table tbody tr').each(function () {
                let l = info.lines.find(x => x.id == $(this).data('line'));
                let pct = parseFloat($(this).find('.ld-pct').val()) || 0;
                let flat = parseFloat($(this).find('.ld-flat').val()) || 0;
                let n = netOf(l, pct, flat);
                let tooHigh = !l.doctor_fully_waived && l.doctor_fee > 0 && n.natural < l.doctor_fee;
                $(this).find('.ld-net').text(fmt(n.amount)).toggleClass('text-danger', tooHigh);
                if (tooHigh) { bad = true; }
                delta += l.amount - n.amount;
            });
            let newDue = info.due_amount - delta;
            let msg = 'Net change in bill: <strong>' + (delta >= 0 ? '-' : '+') + '&#8377;' + fmt(Math.abs(delta)) +
                '</strong> &rarr; new total &#8377;' + fmt(info.total_amount - delta) + ', balance due &#8377;' + fmt(newDue);
            if (newDue < -0.001) { msg += '<br><span class="text-danger">More than the balance still due.</span>'; }
            if (bad) { msg += '<br><span class="text-danger">A line (red) cannot go below the doctor\'s fixed payable.</span>'; }
            $('#ld-summary').html(msg);
        };

        Swal.fire({
            title: 'Add / Modify Discount &mdash; ' + esc(info.invoice_no),
            width: 980,
            html:
                '<div class="text-start small mb-2">Allowed by Admin: <em>' + esc(info.permission_reason) + '</em><br>' +
                'Total &#8377;' + fmt(info.total_amount) + ' &middot; Paid &#8377;' + fmt(info.paid_amount) + ' &middot; Due &#8377;' + fmt(info.due_amount) + '</div>' +
                '<div style="max-height:45vh;overflow:auto"><table id="ld-table" class="table table-sm align-middle mb-2">' +
                '<thead><tr><th class="text-start">Test</th><th class="text-end">Rate</th><th class="text-end">Std. disc.</th>' +
                '<th style="width:110px">Extra %</th><th style="width:130px">Extra &#8377;</th><th class="text-end">Net</th></tr></thead>' +
                '<tbody>' + rowsHtml + '</tbody></table></div>' +
                '<div id="ld-summary" class="small text-start mb-2"></div>' +
                '<select id="ld-approver" class="form-select mb-2"><option value="">Select approving authority</option>' +
                info.approvers.map(a => '<option value="' + a.id + '">' + esc(a.name) + '</option>').join('') + '</select>' +
                '<textarea id="ld-remarks" class="form-control" rows="2" maxlength="500" placeholder="Remarks (who requested / why)"></textarea>',
            showCancelButton: true,
            showDenyButton: !!window.isAdminUser,
            denyButtonText: 'Withdraw permission',
            confirmButtonText: 'Save Discount',
            didOpen: () => { $('#ld-table').on('input', 'input', recalc); recalc(); },
            preConfirm: () => {
                let remarks = ($('#ld-remarks').val() || '').trim();
                let approver = $('#ld-approver').val();
                let anyDiscount = false;
                $('#ld-table tbody tr').each(function () {
                    if ((parseFloat($(this).find('.ld-pct').val()) || 0) > 0 || (parseFloat($(this).find('.ld-flat').val()) || 0) > 0) { anyDiscount = true; }
                });
                if (anyDiscount && !approver) { Swal.showValidationMessage('Select the approving authority.'); return false; }
                if (!remarks) { Swal.showValidationMessage('Enter remarks.'); return false; }
                let lines = [];
                $('#ld-table tbody tr').each(function () {
                    lines.push({
                        id: $(this).data('line'),
                        additional_discount_percent: parseFloat($(this).find('.ld-pct').val()) || 0,
                        additional_discount_amount: parseFloat($(this).find('.ld-flat').val()) || 0
                    });
                });
                return { lines: lines, remarks: remarks, approved_by: approver || null };
            }
        }).then((result) => {

            if (result.isDenied) {
                $.post('/diagnostic-invoice/' + id + '/discount-permission/revoke', { _token: csrf })
                    .always(function () { loadInvoices(); });
                return;
            }

            if (!result.isConfirmed) {
                return;
            }

            $.ajax({
                url: '/diagnostic-invoice/' + id + '/discount-lines',
                type: 'POST',
                contentType: 'application/json',
                headers: { 'X-CSRF-TOKEN': csrf },
                data: JSON.stringify(result.value),
                success: function (response) {
                    Swal.fire({ icon: 'success', title: 'Saved', text: response.message });
                    loadInvoices();
                },
                error: function (xhr) {
                    Swal.fire({ icon: 'error', title: 'Error', text: xhr.responseJSON?.message || 'Unable to save the discount.' });
                }
            });
        });

    }).fail(function (xhr) {
        Swal.fire({ icon: 'error', title: 'Error', text: xhr.responseJSON?.message || 'Unable to load the invoice items.' });
        loadInvoices();
    });
});

$(document).on(
    'click',
    '.resendWhatsapp',
    function () {

        let id = $(this).data('id');
        let btn = $(this);

        btn.prop('disabled', true);

        Swal.fire({
            title: 'Please wait...',
            text: 'We are sending WhatsApp message',
            allowOutsideClick: false,
            allowEscapeKey: false,
            showConfirmButton: false,
            didOpen: function () {
                Swal.showLoading();
            }
        });

        $.ajax({

            url:
                '/diagnostic-invoice/send-whatsapp/' +
                id,

            type: 'POST',

            data: {
                _token:
                    $('meta[name="csrf-token"]').attr('content')
            },

            success: function (response) {

                btn.prop('disabled', false);

                Swal.fire({
                    icon: 'success',
                    title: response.message
                });

                loadInvoices();
            },

            error: function (xhr) {

                btn.prop('disabled', false);

                Swal.fire({
                    icon: 'error',
                    title: 'Error',
                    text:
                        xhr.responseJSON?.message
                        || 'WhatsApp sending failed.'
                });
            }
        });
    }
);

$(document).on(
    'change',
    '#doctor_visit_id',
    function () {

        let doctorName =
            $(this)
                .find(':selected')
                .data('doctor') || '';

        if (doctorName !== '') {

            $('#referred_doctor')
                .val(doctorName)
                .prop('readonly', true);

        } else {

            $('#referred_doctor')
                .val('Dr. ')
                .prop('readonly', false);
        }

        recalculateStandardDiscountsForAllRows();
    }
);

/*
|--------------------------------------------------------------------------
| RECALCULATE STANDARD DISCOUNTS -- fires when the Doctor Visit Reference
| changes (selecting one grants In-House eligibility for this invoice; see
| Business Rule 3). Re-evaluates every current test row using the
| now-final eligibility state (Senior Citizen / Employee-Member already set
| at patient-selection time, In-House set here) and takes the higher of the
| age-tier and member-tier rate per row, same rule as populateTestRow().
|--------------------------------------------------------------------------
*/

function recalculateStandardDiscountsForAllRows() {

    window.isInHousePatient =
        $('#doctor_visit_id').val() !== '';

    $('#testTable tbody tr.mainRow').each(function () {

        let mainRow = $(this);

        // Auto-added package component rows are zero-rate placeholders,
        // not independently discountable.
        if (mainRow.attr('data-package-owner')) return;

        let itemCodeSub = mainRow.find('.test').val();
        let testData = testDataByCode[itemCodeSub];

        if (!testData) return;

        applyStandardDiscount(
            mainRow,
            parseFloat(testData.discount_percent) || 0,
            parseFloat(testData.discount_other_lab) || 0,
            parseFloat(testData.member_discount) || 0,
            parseFloat(testData.discount_member_other_lab) || 0,
            parseFloat(testData.discount_senior_citizen) || 0
        );

        mainRow.find('.standardDiscount').trigger('change');
    });
}
/*
|--------------------------------------------------------------------------
| AUTO-CATEGORY -- staff adding several test lines in a row are usually
| staying within the same category (a pathology panel, several Cardiology
| tests, etc.), so pre-select each newly added row's category with
| whatever the most recently selected row used, instead of making them
| reselect it from the dropdown every time. Purely a convenience default --
| still just a normal (non-locked) selection, so it can be freely changed,
| and the existing "SAME CATEGORY VALIDATION" block in the .category change
| handler still enforces the one real hard rule (Pathology can't mix with
| non-Pathology) regardless of how the value was set.
|--------------------------------------------------------------------------
*/

function lastSelectedCategoryValue() {

    let lastValue = null;

    $('#testTable tbody tr.mainRow').each(function () {

        let value = $(this).find('.category').val();

        if (value) {
            lastValue = value;
        }
    });

    return lastValue;
}

/*
|--------------------------------------------------------------------------
| ADD TEST ROW
|--------------------------------------------------------------------------
*/

/*
|--------------------------------------------------------------------------
| PER-TEST DATE -- each test line carries its own test date in a hidden
| .rowTestDate field. It starts as the invoice's Test Date (so by default
| every test has the same date); the "Item-wise Dates" window above the
| table lists every selected test (a package's components included) and
| lets any of them be given a different date. A line whose date was
| changed there is left alone when the invoice-level Test Date changes.
|--------------------------------------------------------------------------
*/

function invoiceTestDateValue() {
    return $('#test_date').val() || '';
}

function setRowTestDate(input, value) {

    if (!input) return;

    input.value = value || '';
}

function applyInvoiceTestDateToRows() {

    let value = invoiceTestDateValue();

    $('#testTable tbody tr.mainRow .rowTestDate').each(function () {

        if (this.dataset.manual !== '1') {
            setRowTestDate(this, value);
        }
    });

    refreshItemDatesHint();
}

// "n items have a different date" note beside the button
function refreshItemDatesHint() {

    let base = invoiceTestDateValue();
    let different = 0;

    $('#testTable tbody tr.mainRow .rowTestDate').each(function () {
        if (this.dataset.manual === '1' && this.value && this.value !== base) {
            different++;
        }
    });

    $('#itemDatesHint').text(different ? different + ' item' + (different > 1 ? 's' : '') + ' with a different date' : '');
}

// the lines the window lists: every selected test; a package line becomes a
// heading over its components (whose rows are hidden on this screen)
function itemDateEntries() {

    let entries = [];

    $('#testTable tbody tr.mainRow').each(function () {

        let row = $(this);
        let sub = row.find('.test').val();

        if (!sub) return;

        let name = row.find('.test option:selected').text().trim();
        let token = row.attr('data-package-token');
        let hasComponents = token
            && $('#testTable tbody tr.mainRow[data-package-owner="' + token + '"]').length > 0;

        if (hasComponents) {
            entries.push({ heading: true, name: name });
        } else {
            entries.push({
                heading: false,
                name: name,
                indent: !!row.attr('data-package-owner'),
                input: row.find('.rowTestDate')[0]
            });
        }
    });

    return entries;
}

function openItemDatesModal() {

    let entries = itemDateEntries();
    let body = $('#itemDatesBody').empty();
    let base = invoiceTestDateValue();

    $('#itemDatesEmpty').toggle(entries.length === 0);
    $('#itemDatesTable').toggle(entries.length > 0);
    $('#itemDatesApplyAll').toggle(entries.length > 0);

    entries.forEach(function (e) {

        if (e.heading) {
            let head = $('<td colspan="2" class="fw-semibold"></td>').text(e.name);
            body.append($('<tr class="table-light"></tr>').append(head));
            return;
        }

        let nameCell = $('<td></td>').text(e.name);

        if (e.indent) nameCell.addClass('ps-4');

        let box = $('<input type="text" class="form-control form-control-sm itemDateInput" autocomplete="off">');
        box[0]._target = e.input;

        body.append($('<tr></tr>').append(nameCell, $('<td style="width:200px"></td>').append(box)));

        flatpickr(box[0], {
            dateFormat: 'Y-m-d',
            altInput: true,
            altFormat: 'd-m-Y',
            allowInput: true,
            defaultDate: (e.input && e.input.value) || base || null
        });
    });

    // flatpickr copies the class to its visible box; keep it compact
    body.find('input.flatpickr-input').each(function () {
        if (this.type !== 'hidden') this.className = 'form-control form-control-sm flatpickr-input';
    });

    let all = document.getElementById('itemDatesApplyAllInput');

    if (all && all._flatpickr) {
        all._flatpickr.clear();
    }

    bootstrap.Modal.getOrCreateInstance(document.getElementById('itemDatesModal')).show();
}

$(document).on('click', '#itemDatesBtn', openItemDatesModal);

$(document).on('click', '#itemDatesApplyAllBtn', function () {

    let all = document.getElementById('itemDatesApplyAllInput');
    let value = all && all._flatpickr ? all._flatpickr.input.value : '';

    if (!value) return;

    $('#itemDatesBody .itemDateInput').each(function () {
        if (this._flatpickr) this._flatpickr.setDate(value, false);
    });
});

$(document).on('click', '#itemDatesSaveBtn', function () {

    let base = invoiceTestDateValue();

    $('#itemDatesBody .itemDateInput').each(function () {

        let target = this._target;
        let value = this._flatpickr ? this._flatpickr.input.value : this.value;

        if (!target) return;

        setRowTestDate(target, value || base);

        if ((value || base) !== base) {
            target.dataset.manual = '1';
        } else {
            delete target.dataset.manual;
        }
    });

    refreshItemDatesHint();

    bootstrap.Modal.getOrCreateInstance(document.getElementById('itemDatesModal')).hide();
});

$(function () {

    $('#test_date').on('change', applyInvoiceTestDateToRows);

    if (typeof flatpickr !== 'undefined' && document.getElementById('itemDatesApplyAllInput')) {
        flatpickr('#itemDatesApplyAllInput', { dateFormat: 'Y-m-d', altInput: true, altFormat: 'd-m-Y', allowInput: true });
    }

    // the invoice-level picker is created by flatpickr-dmy.init.js; hook its
    // own change callback too in case it does not emit a native change event
    setTimeout(function () {

        let inst = document.getElementById('test_date') && document.getElementById('test_date')._flatpickr;

        if (inst && !inst._rowDatesHooked) {
            inst._rowDatesHooked = true;
            inst.config.onChange.push(applyInvoiceTestDateToRows);
        }
    }, 0);
});

function addTestRow(applyAutoCategory = true) {
    rowIndex++;

    let html = `

<tr class="mainRow">

    <td>
        <input type="hidden" name="tests[${rowIndex}][test_date]" class="rowTestDate">
        <select
            name="tests[${rowIndex}][item_code]"
            class="form-select category">

            ${window.categoryOptions}

        </select>
    </td>

    <td>

        <select
            name="tests[${rowIndex}][item_code_sub]"
            class="form-select test">

            <option value="">
                Select Test
            </option>

        </select>

        <input
            type="hidden"
            name="tests[${rowIndex}][test_name]"
            class="test_name">

        <input
            type="hidden"
            name="tests[${rowIndex}][package_parent_item_code_sub]"
            class="packageParentItemCodeSub">

    </td>

    <td>

        <input
            type="number"
            name="tests[${rowIndex}][rate]"
            class="form-control rate"
            readonly>

    </td>

    <td>

        <input
            type="number"
            name="tests[${rowIndex}][standard_discount]"
            class="form-control standardDiscount"
            value="0"
            readonly>

    </td>

    <td>

        <input
            type="number"
            name="tests[${rowIndex}][amount]"
            class="form-control amount"
            readonly>

    </td>

    <td>

        <select
            name="tests[${rowIndex}][doctor_id]"
            class="form-select doctorSelect">

            <option value="">
                Select Doctor / Staff
            </option>

        </select>

    </td>

    <td>

        <input
            type="number"
            name="tests[${rowIndex}][payment_value]"
            class="form-control paymentValue"
            readonly>

        <div class="form-check mt-1 waiveDoctorPaymentWrap" style="display:none;">

            <input
                type="checkbox"
                name="tests[${rowIndex}][doctor_payment_waived]"
                value="1"
                class="form-check-input waiveDoctorPayment"
                id="waive_${rowIndex}">

            <label class="form-check-label small" for="waive_${rowIndex}">
                Doctor waives payment
            </label>

            <input
                type="number"
                step="0.01"
                min="0"
                name="tests[${rowIndex}][doctor_payment_waived_amount]"
                class="form-control form-control-sm mt-1 waivePartialAmount"
                placeholder="Partial waive (Rs.)"
                title="Amount of the doctor's fee the doctor gives up (less than the full fee)">

        </div>

    </td>

    <td>

        <button
            type="button"
            class="btn btn-info btn-sm toggleDetails">

            ▼

        </button>

        <button
            type="button"
            class="btn btn-danger btn-sm removeRow">

            X

        </button>

    </td>

</tr>

<tr class="detailRow" style="display:none;">

<td colspan="8">

<div class="row g-2">

    <div class="col-md-3">

        <label>Addl Disc %</label>

        <input
            type="number"
            name="tests[${rowIndex}][additional_discount_percent]"
            class="form-control additionalDiscountPercent"
            value="0">

    </div>

    <div class="col-md-2">

        <label>Addl Amt</label>

        <input
            type="number"
            name="tests[${rowIndex}][additional_discount_amount]"
            class="form-control additionalDiscountAmount"
            value="0">

    </div>

    <div class="col-md-2">

        <label>Approved By</label>

        <select
            name="tests[${rowIndex}][discount_approved_by]"
            class="form-select discountApprovedBy">

            <option value="">
                Select
            </option>

            ${window.discountApproverOptions}

        </select>

    </div>

    <div class="col-md-2">

        <label>Remarks</label>

        <input
            type="text"
            name="tests[${rowIndex}][remarks]"
            class="form-control">

    </div>

    <div class="col-md-3 applyDiscountToAllWrap" style="display:none;">

        <label>&nbsp;</label>

        <div class="form-check mt-2">

            <input
                type="checkbox"
                class="form-check-input applyDiscountToAll"
                id="applyAll_${rowIndex}"
                disabled>

            <label class="form-check-label small" for="applyAll_${rowIndex}">
                Same Disc % for all items
            </label>

        </div>

    </div>

</div>

</td>


</tr>

<tr class="reasonRow">

<td colspan="8" class="py-1">

    <small class="text-muted discountReasonText"></small>

</td>

</tr>
`;

    $("#testTable tbody")
        .append(html);

    setRowTestDate($('#testTable tbody tr.mainRow:last .rowTestDate')[0], invoiceTestDateValue());

    refreshApplyDiscountToAll();

    $('#addRow').prop('disabled', true);
    $('#testTable tbody tr.mainRow .category')
        .addClass('locked-category');

    $('#testTable tbody tr.mainRow:last .category')
        .removeClass('locked-category');

    // Skipped for package-component rows (called with applyAutoCategory =
    // false from the package-expansion loop) -- that code deterministically
    // sets each component's category/test itself right after this call
    // returns. Triggering a real 'change' here would kick off the
    // .category handler's async tests-for-category AJAX call, whose
    // response lands *after* the expansion loop's own synchronous setup
    // and overwrites it -- wiping out the component's selected test and
    // leaving the last row incomplete ("Complete Previous Row First").
    if (applyAutoCategory) {

        let defaultCategory = lastSelectedCategoryValue();

        if (defaultCategory) {

            $('#testTable tbody tr.mainRow:last .category')
                .val(defaultCategory)
                .trigger('change');
        }
    }
}



$(document).on(
    'click',
    '.toggleDetails',
    function () {

        let detailsRow =
            $(this)
                .closest('tr')
                .next('.detailRow');

        detailsRow.toggle();

        $(this).text(
            detailsRow.is(':visible')
                ? '▲'
                : '▼'
        );
    }
);

/*
|--------------------------------------------------------------------------
| ADD ROW
|--------------------------------------------------------------------------
*/

$(document).on("click", "#addRow", function () {

    let lastRow =
        $('#testTable tbody tr.mainRow:last');

    let category =
        lastRow.find('.category').val();

    let test =
        lastRow.find('.test').val();

    if (!category || !test) {

        Swal.fire({
            icon: 'warning',
            title: 'Complete Previous Row First'
        });

        return;
    }

    /*
    |--------------------------------------------------------------------------
    | LOCK PREVIOUS ROW CATEGORY
    |--------------------------------------------------------------------------
    */

    lastRow.find('.category')
        .addClass('locked-category');

    addTestRow();
});
function checkLastRowCompletion() {

    let lastMainRow =
        $('#testTable tbody tr.mainRow:last');

    if (lastMainRow.length === 0) {

        $('#addRow').prop('disabled', true);

        return;
    }

    let category =
        lastMainRow.find('.category').val();

    let test =
        lastMainRow.find('.test').val();

    $('#addRow').prop(
        'disabled',
        !(category && test)
    );
}
/*
|--------------------------------------------------------------------------
| REMOVE ROW
|--------------------------------------------------------------------------
*/

$(document).on(
    "click",
    ".removeRow",
    function () {

        let mainRow =
            $(this).closest('tr');

        // The first row owns the "same discount for all" source values.
        if (mainRow.is($('#testTable tbody tr.mainRow').first())) {

            mainRow.next('.detailRow')
                .find('.applyDiscountToAll').prop('checked', false);

            releaseApplyDiscountToAll();
        }

        // If this row is itself a package (its component rows are hidden,
        // not gone -- see the package-expansion loop), removing it must
        // take its components with it, or they'd linger in the DOM and
        // still get submitted with no visible trace on screen.
        removePackageComponentRows(mainRow);

        let detailRow =
            mainRow.next('.detailRow');

        detailRow.next('.reasonRow').remove();
        detailRow.remove();

        mainRow.remove();

        /*
        |--------------------------------------------------------------------------
        | LOCK ALL CATEGORIES
        |--------------------------------------------------------------------------
        */

        $('#testTable tbody tr.mainRow .category')
            .addClass('locked-category');

        /*
        |--------------------------------------------------------------------------
        | UNLOCK LAST ROW ONLY
        |--------------------------------------------------------------------------
        */

        $('#testTable tbody tr.mainRow:last .category')
            .removeClass('locked-category');

        calculateTotal();

        refreshApplyDiscountToAll();

        checkLastRowCompletion();
    }
);

/*
|--------------------------------------------------------------------------
| LOAD TESTS
|--------------------------------------------------------------------------
*/

$(document).on(
    "change",
    ".category",
    function () {

        let mainRow = $(this).closest('tr');

        let detailRow =
            mainRow.next('.detailRow');

        let categoryName =
            ($(this)
                .find(':selected')
                .data('category-name') || '')
                .toUpperCase();

        /*
        |--------------------------------------------------------------------------
        | MANUAL CATEGORY
        |--------------------------------------------------------------------------
        */

        if (categoryName.includes('MANUAL')) {

            mainRow.find('.rate')
                .val('')
                .prop('readonly', true);

            mainRow.find('.standardDiscount')
                .val(0)
                .prop('readonly', true);

            detailRow.find('.additionalDiscountPercent')
                .val(0)
                .prop('readonly', true);

            detailRow.find('.additionalDiscountAmount')
                .val(0)
                .prop('readonly', true);

            detailRow.find('.discountApprovedBy')
                .val('')
                .prop('disabled', true);

            mainRow.find('.amount')
                .val('')
                .prop('readonly', false);
        } else {

            mainRow.find('.rate')
                .prop('readonly', true);

            mainRow.find('.standardDiscount')
                .val(0)
                .prop('readonly', true);

            detailRow.find('.additionalDiscountPercent')
                .val(0)
                .prop('readonly', false);

            detailRow.find('.additionalDiscountAmount')
                .val(0)
                .prop('readonly', false);

            detailRow.find('.discountApprovedBy')
                .val('')
                .prop('disabled', false);

            mainRow.find('.amount')
                .prop('readonly', true);
        }

        refreshApplyDiscountToAll();

        let category = $(this).val();


        /*
|--------------------------------------------------------------------------
| SAME CATEGORY VALIDATION
|--------------------------------------------------------------------------
*/

        let firstCategoryName = null;

        $('#testTable tbody tr.mainRow').each(function () {

            let catName =
                (
                    $(this)
                        .find('.category option:selected')
                        .data('category-name') || ''
                ).toUpperCase();

            if (catName) {

                firstCategoryName = catName;

                return false;
            }
        });

        let currentCategoryName =
            (
                $(this)
                    .find(':selected')
                    .data('category-name') || ''
            ).toUpperCase();

        let firstIsPathology =
            firstCategoryName.includes('PATHOLOGY');

        let currentIsPathology =
            currentCategoryName.includes('PATHOLOGY');

        if (
            firstCategoryName &&
            firstIsPathology !== currentIsPathology
        ) {

            Swal.fire({
                icon: 'warning',
                title: 'Invalid Category',
                text:
                    firstIsPathology
                        ? 'Only Pathology categories can be selected.'
                        : 'Pathology category cannot be mixed with other categories.'
            });

            $(this).val('');

            return;
        }

        let dropdown =
            mainRow.find('.test');

        mainRow.find('.test').val('');
        mainRow.find('.amount').val('');
        mainRow.find('.rate').val('');
        mainRow.find('.test_name').val('');
        mainRow.find('.doctorSelect').html(
            '<option value="">Select Doctor / Staff</option>'
        );
        mainRow.find('.paymentValue').val('').removeData('waived-actual-value');
        mainRow.find('.amount').removeData('pre-waiver-amount');
        mainRow.find('.waiveDoctorPayment').prop('checked', false);
    mainRow.find('.waivePartialAmount').val('');
        mainRow.find('.waiveDoctorPaymentWrap').hide();
        calculateTotal();

        $.ajax({

            url:
                '/diagnostic-invoice/tests/' +
                category,

            type: 'GET',

            success: function (data) {

                testsByCategory[category] = data;

                $.each(data, function (i, row) {
                    testDataByCode[row.item_code_sub] = row;
                });

                buildTestDropdown(dropdown, data);
            }
        });
        checkLastRowCompletion();
    }

);

/*
|--------------------------------------------------------------------------
| BUILD TEST DROPDOWN OPTIONS (shared by category-change AJAX and
| test-package expansion, which reuses already-loaded category data)
|--------------------------------------------------------------------------
*/

function buildTestDropdown(dropdown, tests) {

    dropdown.html(`
        <option value="">
            Select Test
        </option>
    `);

    $.each(tests, function (i, row) {

        dropdown.append(`

            <option
                value="${row.item_code_sub}"
                data-rate="${row.rate}"
                data-name="${row.item_description_sub}"
                data-discount-percent="${row.discount_percent || 0}"
                data-discount-other-lab="${row.discount_other_lab || 0}"
                data-discount-member="${row.member_discount || 0}"
                data-discount-member-other-lab="${row.discount_member_other_lab || 0}"
                data-discount-senior-citizen="${row.discount_senior_citizen || 0}">

                ${row.item_description_sub}

            </option>

        `);
    });
}


function enableInvoiceSection() {

    $('#testSection').show();
    $('#invoiceSection').show();
}

function disableInvoiceSection() {

    $('#testSection').hide();
    $('#invoiceSection').hide();
}


/*
|--------------------------------------------------------------------------
| TEST CHANGE
|--------------------------------------------------------------------------
*/

/*
|--------------------------------------------------------------------------
| APPLY STANDARD DISCOUNT -- shared by populateTestRow() (new/changed test
| row) and recalculateStandardDiscountsForAllRows() (Doctor Visit Reference
| toggled). Senior Citizen / Member-Family eligibility always applies; an
| In-House link (Doctor Visit Reference selected) grants age-tier
| eligibility in its own right and overrides the result only if its rate is
| higher -- Math.max() naturally implements "override if higher, else keep
| existing". Writes .standardDiscount and the per-row reason line, and
| returns the numbers for the caller's own .amount calculation.
|--------------------------------------------------------------------------
*/

function applyStandardDiscount(mainRow, d1, d2, d3, d4, d5 = 0) {

    let ageOrInHouseRate =
        (window.isSeniorCitizen || window.isInHousePatient)
            ? Math.max(d1, d2)
            : 0;

    // "Only Senior Citizen" rate (d5): for a patient aged 60+ ONLY -- an
    // In-House patient who is not a senior does not get it.
    let seniorOnlyWins = false;

    if (window.isSeniorCitizen && d5 > ageOrInHouseRate) {
        ageOrInHouseRate = d5;
        seniorOnlyWins = true;
    }

    let memberRate =
        window.isEmployeeMember
            ? Math.max(d3, d4)
            : 0;

    let standardDiscount =
        Math.max(ageOrInHouseRate, memberRate);

    let reasons = [];

    if (standardDiscount > 0) {

        if (ageOrInHouseRate === standardDiscount) {

            if (window.isSeniorCitizen) reasons.push('Senior Citizen');
            if (window.isInHousePatient && !seniorOnlyWins) reasons.push('In-House Patient');
        }

        if (memberRate === standardDiscount) {
            reasons.push('Member / Employee / Family Member');
        }
    }

    let reasonText =
        reasons.length
            ? ('Std Discount ' + standardDiscount + '% applied under: ' + reasons.join(' + ') + ' category.')
            : '';

    mainRow.find('.standardDiscount')
        .val(standardDiscount);

    mainRow.next('.detailRow').next('.reasonRow')
        .find('.discountReasonText')
        .text(reasonText);

    return { standardDiscount, reasonText };
}

/*
|--------------------------------------------------------------------------
| POPULATE A ROW FROM TEST DATA (rate/discount/amount + doctor-payment
| lookup). Shared by direct test selection and test-package expansion.
| `testData` shape matches a getTests() row: item_code_sub,
| item_description_sub, rate, discount_percent, discount_other_lab,
| member_discount, discount_member_other_lab, discount_senior_citizen.
|--------------------------------------------------------------------------
*/

/*
|--------------------------------------------------------------------------
| MANUAL CATEGORY -- FALLBACK SPECIALISATION (for the "no preset
| doctor_test_payment_masters rule" branch of loadDoctorDropdownForItem()).
| Dental Manual items are all dental work, so when an item has no configured
| doctor_test_payment_masters row, the fallback offers every DENTAL-
| specialisation doctor instead, amount typed by hand. Every other manual
| category (e.g. Miscellaneous Manual) has no such fallback -- the doctor/
| staff dropdown there is driven strictly by doctor_test_payment_masters:
| only doctors/staff with a configured row for the selected item show up
| (a payment_value of 0 still counts as configured), and if none are
| configured the row simply has no doctor to pick, same as any regular
| test with no payment rule.
|--------------------------------------------------------------------------
*/

function getManualFallbackSpecialisation(categoryName) {

    return (categoryName.includes('MANUAL') && categoryName.includes('DENTAL'))
        ? 'DENTAL'
        : null;
}

function populateTestRow(mainRow, testData, forceZeroAmount = false) {

    let detailRow =
        mainRow.next('.detailRow');

    let rate =
        forceZeroAmount ? 0 : (parseFloat(testData.rate) || 0);

    let categoryName =
        (
            mainRow
                .find('.category option:selected')
                .data('category-name') || ''
        ).toUpperCase();

    loadDoctorDropdownForItem(mainRow, testData.item_code_sub, categoryName);

    let d1 =
        forceZeroAmount ? 0 : (parseFloat(testData.discount_percent) || 0);

    let d2 =
        forceZeroAmount ? 0 : (parseFloat(testData.discount_other_lab) || 0);

    let d3 =
        forceZeroAmount ? 0 : (parseFloat(testData.member_discount) || 0);

    let d4 =
        forceZeroAmount ? 0 : (parseFloat(testData.discount_member_other_lab) || 0);

    let d5 =
        forceZeroAmount ? 0 : (parseFloat(testData.discount_senior_citizen) || 0);

    mainRow.find('.rate')
        .val(rate);

    detailRow.find('.additionalDiscountPercent')
        .val(0);

    detailRow.find('.additionalDiscountAmount')
        .val(0);

    detailRow.find('.discountApprovedBy')
        .val('');

    mainRow.find('.test_name')
        .val(testData.item_description_sub);

    // Senior Citizen / Member-Family eligibility applies to every row as
    // soon as it's known (no gating on the Doctor Visit Reference). If the
    // patient additionally has an In-House link (a Doctor Visit Reference
    // selected for this invoice), that grants age-tier eligibility in its
    // own right and overrides the currently-applied rate *only if higher*
    // -- see applyStandardDiscount(), which both this function and
    // recalculateStandardDiscountsForAllRows() share. Setting .standardDiscount
    // and triggering 'change' (rather than computing .amount inline here)
    // routes through the single shared formula below, which also enforces
    // the doctor-payable floor -- the patient's amount for a line can never
    // be discounted below what's owed to the doctor for it, if any.
    applyStandardDiscount(mainRow, d1, d2, d3, d4, d5);

    mainRow.find('.standardDiscount').trigger('change');

    refreshApplyDiscountToAll();
}

/*
|--------------------------------------------------------------------------
| SAME ADDITIONAL DISCOUNT % FOR ALL ITEMS
|--------------------------------------------------------------------------
| The checkbox lives only in the first item's detail row. It is enabled
| once that row has an Addl Disc % and an Approved By; checking it copies
| both onto every other item (and locks them there). Manual-category rows
| and hidden package-component rows are left out.
*/

function isManualRow(mainRow) {
    return (
        mainRow.find('.category option:selected').data('category-name') || ''
    ).toUpperCase().includes('MANUAL');
}

function releaseApplyDiscountToAll() {

    $('#testTable tbody tr.mainRow').each(function () {

        let detailRow = $(this).next('.detailRow');

        let percent = detailRow.find('.additionalDiscountPercent');

        if (!percent.hasClass('appliedFromFirst')) {
            return;
        }

        percent
            .removeClass('appliedFromFirst discOverridden')
            .prop('readonly', false)
            .val(0)
            .trigger('change');

        detailRow.find('.discountApprovedBy')
            .removeClass('appliedFromFirst')
            .css('pointer-events', '')
            .removeAttr('tabindex')
            .val('')
            .trigger('change');
    });
}

// Addl Disc % and Addl Amt are mutually exclusive per item: whichever one
// has a value locks the other.
function syncAddlDiscountExclusivity() {

    $('#testTable tbody tr.mainRow').each(function () {

        let detailRow = $(this).next('.detailRow');

        if (isManualRow($(this)) || detailRow.find('.locked-discount').length) {
            return;
        }

        let percent = detailRow.find('.additionalDiscountPercent');
        let amount = detailRow.find('.additionalDiscountAmount');

        let hasPercent = (parseFloat(percent.val()) || 0) > 0;
        let hasAmount = (parseFloat(amount.val()) || 0) > 0;

        percent.prop('readonly', hasAmount);
        amount.prop('readonly', hasPercent);
    });
}

$(document).on(
    'input change',
    '.additionalDiscountPercent, .additionalDiscountAmount',
    syncAddlDiscountExclusivity
);

function refreshApplyDiscountToAll() {

    applyDiscountToAllCore();

    syncAddlDiscountExclusivity();
}

function applyDiscountToAllCore() {

    let rows = $('#testTable tbody tr.mainRow');

    if (rows.length === 0) {
        return;
    }

    let first = rows.first();
    let firstDetail = first.next('.detailRow');

    $('#testTable .applyDiscountToAllWrap').hide();
    firstDetail.find('.applyDiscountToAllWrap').show();

    let checkbox = firstDetail.find('.applyDiscountToAll');

    let percent =
        parseFloat(firstDetail.find('.additionalDiscountPercent').val()) || 0;

    let approver = firstDetail.find('.discountApprovedBy').val();

    let eligible = percent > 0 && !!approver && !isManualRow(first);

    checkbox.prop('disabled', !eligible);

    if (!eligible && checkbox.is(':checked')) {

        checkbox.prop('checked', false);
        releaseApplyDiscountToAll();

        return;
    }

    if (!checkbox.is(':checked')) {
        return;
    }

    rows.not(first).each(function () {

        let row = $(this);

        let detailRow = row.next('.detailRow');

        if (isManualRow(row) || detailRow.find('.locked-discount').length) {
            return;
        }

        let percentInput = detailRow.find('.additionalDiscountPercent');

        // A row the user edited by hand keeps its own % (and amount); it
        // still follows the first row's approver.
        if (!percentInput.hasClass('discOverridden')) {

            detailRow.find('.additionalDiscountAmount').val(0);

            percentInput
                .addClass('appliedFromFirst')
                .prop('readonly', false)
                .val(percent)
                .trigger('change');

        } else {
            percentInput.addClass('appliedFromFirst');
        }

        detailRow.find('.discountApprovedBy')
            .addClass('appliedFromFirst')
            .css('pointer-events', 'none')
            .attr('tabindex', -1)
            .val(approver)
            .trigger('change');
    });
}

// A manual edit (real user event, not a programmatic .trigger()) of an
// auto-applied % marks that row as overridden so later changes to the first
// row no longer overwrite it.
$(document).on('input change', '.additionalDiscountPercent.appliedFromFirst', function (e) {

    if (e.originalEvent) {
        $(this).addClass('discOverridden');
    }
});

$(document).on('change', '.applyDiscountToAll', function () {

    if (!$(this).is(':checked')) {
        releaseApplyDiscountToAll();
    }

    refreshApplyDiscountToAll();
});

$(document).on(
    'input change',
    '.additionalDiscountPercent, .discountApprovedBy',
    function () {

        let mainRow = $(this).closest('tr').prev('.mainRow');

        if (mainRow.is($('#testTable tbody tr.mainRow').first())) {
            refreshApplyDiscountToAll();
        }
    }
);

/*
|--------------------------------------------------------------------------
| LOAD DOCTOR DROPDOWN FOR AN ITEM -- shared by populateTestRow() (regular,
| non-manual tests) and the manual-category branch of the .test change
| handler (manual categories skip populateTestRow() entirely, since there's
| no rate/discount to look up -- but they still need this doctor-payment
| lookup). `categoryName` is '' for regular tests, or the selected row's
| category name (upper-cased) for manual categories.
|
| For a MANUAL category, any doctor_test_payment_masters row found is only
| a starting suggestion, never a fixed preset: the total amount for a
| manual line is itself typed by hand (see the .rate handling in the .test
| change handler), so the doctor/staff's share of it has to be typeable
| too -- data-editable-payment="1" keeps .paymentValue editable instead of
| readonly once a doctor is picked (see the .doctorSelect handler below).
|--------------------------------------------------------------------------
*/

function loadDoctorDropdownForItem(mainRow, itemCodeSub, categoryName) {

    categoryName = categoryName || '';

    let isManualCategory =
        categoryName.includes('MANUAL');

    let manualFallbackSpecialisation =
        getManualFallbackSpecialisation(categoryName);

    // Any waiver in effect belonged to the previous doctor/fee for this
    // row -- reset before the dropdown (and paymentValue it depends on)
    // gets rebuilt below.
    mainRow.find('.amount').removeData('pre-waiver-amount');
    mainRow.find('.paymentValue').removeData('waived-actual-value');
    mainRow.find('.waiveDoctorPayment').prop('checked', false);
    mainRow.find('.waivePartialAmount').val('');
    mainRow.find('.waiveDoctorPaymentWrap').hide();

    $.get(
        '/diagnostic-invoice/doctor-payments/' +
        itemCodeSub,

        function (rows) {

            let doctorDropdown =
                mainRow.find('.doctorSelect');

            doctorDropdown.html('');
            doctorDropdown.removeClass('border border-danger');
            doctorDropdown.removeAttr('data-manual-payment');
            doctorDropdown.removeAttr('data-editable-payment');

            if (rows.length === 0) {

                /*
                |--------------------------------------------------------------------------
                | DENTAL MANUAL, NO PRESET RULE FOR THIS ITEM -- most Dental
                | Manual items have no doctor_test_payment_masters entry at
                | all, unlike other categories. Offer every DENTAL-
                | specialisation doctor instead, optional, with the payment
                | amount typed by hand (there's nothing to preset it from).
                | Other manual categories get no such fallback -- see
                | getManualFallbackSpecialisation().
                |--------------------------------------------------------------------------
                */

                if (manualFallbackSpecialisation) {

                    loadDentalDoctorsForRow(mainRow);

                    return;
                }

                mainRow.find('.paymentValue')
                    .val('')
                    .prop('readonly', true);

                return;
            }

            /*
            |--------------------------------------------------------------------------
            | ONLY ALL DOCTORS RECORD
            |--------------------------------------------------------------------------
            */

            if (
                rows.length === 1 &&
                rows[0].doctor_id == 999
            ) {

                doctorDropdown.append(
                    '<option value="999">ALL DOCTORS</option>'
                );

                doctorDropdown.val('999');

                if (isManualCategory) {
                    doctorDropdown.attr('data-editable-payment', '1');
                }

                mainRow.find('.paymentValue')
                    .val(rows[0].payment_value)
                    .prop('readonly', !isManualCategory);

                return;
            }

            doctorDropdown.append(
                '<option value="">Select Doctor / Staff</option>'
            );

            /*
            |--------------------------------------------------------------------------
            | DOCTOR SELECTION REQUIRED
            |--------------------------------------------------------------------------
            */
            doctorDropdown.addClass('border border-danger');
            $.each(rows, function (i, row) {

                if (row.doctor_id != 999) {

                    doctorDropdown.append(
                        `<option
                            value="${row.doctor_id}"
                            data-payment="${row.payment_value}">
                            ${row.doctor_name}
                        </option>`
                    );
                }
            });

            if (isManualCategory) {
                doctorDropdown.attr('data-editable-payment', '1');
            }

            mainRow.find('.paymentValue').prop('readonly', !isManualCategory);
        }
    );
}

/*
|--------------------------------------------------------------------------
| DENTAL MANUAL -- DOCTOR LIST BY SPECIALISATION
|--------------------------------------------------------------------------
| Used only when getDoctorPayments() found no preset rule for the selected
| Dental Manual item. Doctor selection is optional here (unlike the normal,
| preset-rule flow where a doctor is required) and the payment amount, if
| any, is typed by hand once a doctor is picked -- see the .doctorSelect
| change handler below. Other manual categories (e.g. Miscellaneous Manual)
| have no such fallback -- see getManualFallbackSpecialisation().
|--------------------------------------------------------------------------
*/

function loadDentalDoctorsForRow(mainRow) {

    let doctorDropdown =
        mainRow.find('.doctorSelect');

    mainRow.find('.paymentValue')
        .val('')
        .prop('readonly', true);

    $.get(
        '/diagnostic-invoice/doctors-by-specialisation/DENTAL',

        function (doctors) {

            doctorDropdown.html(
                '<option value="">Select Doctor / Staff (Optional)</option>'
            );

            $.each(doctors, function (i, doctor) {

                doctorDropdown.append(
                    `<option value="${doctor.id}">
                        ${doctor.doctor_name}
                    </option>`
                );
            });

            doctorDropdown.attr('data-manual-payment', '1');
        }
    );
}

/*
|--------------------------------------------------------------------------
| REMOVE A PACKAGE'S PREVIOUSLY ADDED COMPONENT ROWS
|--------------------------------------------------------------------------
| Called whenever the row that a package was selected on changes to a
| different item (another package, a plain test, or is cleared) -- the
| stale component rows it added no longer apply and must not linger.
*/

function removePackageComponentRows(mainRow) {

    let token =
        mainRow.attr('data-package-token');

    if (!token) {
        return;
    }

    $('#testTable tbody tr[data-package-owner="' + token + '"]').each(function () {
        let detailRow = $(this).next('.detailRow');
        detailRow.next('.reasonRow').remove();
        detailRow.remove();
        $(this).remove();
    });

    mainRow.removeAttr('data-package-token');

    $('#testTable tbody tr.mainRow .category')
        .addClass('locked-category');

    $('#testTable tbody tr.mainRow:last .category')
        .removeClass('locked-category');

    calculateTotal();
    checkLastRowCompletion();
}

function isItemAlreadyOnInvoice(itemCodeSub, exceptRow) {

    return $('#testTable tbody tr.mainRow')
        .not(exceptRow)
        .not('[data-package-owner]')
        .filter(function () {
            return $(this).find('.test').val() === itemCodeSub;
        }).length > 0;
}

$(document).on(
    "change",
    ".test",
    function () {
        let selected =
            $(this)
                .find(':selected');

        let mainRow =
            $(this)
                .closest('tr');

        /*
        |--------------------------------------------------------------------------
        | ONE LINE PER ITEM -- an item already billed on another row of this
        | invoice can't be selected again. Package component rows (hidden,
        | zero-rated, tagged data-package-owner) aren't billed lines and are
        | ignored. On a duplicate the row reverts to its previous selection
        | without re-running this handler, so its state stays as it was.
        |--------------------------------------------------------------------------
        */

        let pickedCode = $(this).val();

        if (pickedCode && isItemAlreadyOnInvoice(pickedCode, mainRow)) {

            let previousCode = $(this).data('prevTest') || '';

            $(this).val(previousCode);

            if ($(this).val() !== previousCode) {
                $(this).val('');
            }

            Swal.fire({
                icon: 'warning',
                title: 'Item Already Added',
                text: '"' + (selected.data('name') || selected.text().trim()) +
                    '" is already on this invoice. An item can be invoiced only once per invoice.'
            });

            return;
        }

        $(this).data('prevTest', pickedCode);

        // Whatever this row was previously (a package with auto-added
        // components), it no longer applies now that the selection is
        // changing -- clear out its stale component rows first.
        removePackageComponentRows(mainRow);

        let categoryName =
            (
                mainRow.find('.category option:selected')
                    .data('category-name') || ''
            ).toUpperCase();

        let detailRow =
            mainRow.next('.detailRow');

        if (categoryName.includes('MANUAL')) {

            mainRow.find('.rate').val('');

            mainRow.find('.standardDiscount').val(0);

            detailRow.find('.additionalDiscountPercent').val(0);

            detailRow.find('.additionalDiscountAmount').val(0);

            detailRow.find('.discountApprovedBy').val('');

            mainRow.find('.test_name')
                .val(selected.data('name'));

            // Switching tests invalidates any waiver against the previous
            // test's fee -- clear it before the doctor dropdown is rebuilt
            // below.
            mainRow.find('.amount').removeData('pre-waiver-amount');
            mainRow.find('.paymentValue').removeData('waived-actual-value');
            mainRow.find('.waiveDoctorPayment').prop('checked', false);
    mainRow.find('.waivePartialAmount').val('');
            mainRow.find('.waiveDoctorPaymentWrap').hide();

            /*
            |--------------------------------------------------------------------------
            | MANUAL CATEGORIES -- some items in any manual category DO have
            | a configured doctor_test_payment_masters row (checked here same
            | as any regular test, via getDoctorPayments()), but the amount
            | stays editable rather than a locked-in preset -- see
            | loadDoctorDropdownForItem(). For Dental Manual specifically,
            | items with no configured row fall back to a doctor list,
            | optional, with the amount typed by hand -- other manual
            | categories get no such fallback. See loadDentalDoctorsForRow()
            | / getManualFallbackSpecialisation().
            |--------------------------------------------------------------------------
            */

            if ($(this).val()) {

                loadDoctorDropdownForItem(mainRow, $(this).val(), categoryName);
            }

            checkLastRowCompletion();
            calculateTotal();

            return;
        }

        let selectedCode = $(this).val();

        let testData = testDataByCode[selectedCode];

        /*
        |--------------------------------------------------------------------------
        | TEST PACKAGE -- billed as the package itself, at the package's own
        | rate (e.g. LIPID PROFILE = Rs.600 flat, regardless of what its
        | components would cost individually). Component tests are still
        | added as separate rows -- at Rs.0 each -- purely so every
        | component gets its own row for Test Result Entry to fill in.
        |--------------------------------------------------------------------------
        */

        if (testData && testData.is_package) {

            if (!testData.components || testData.components.length === 0) {

                Swal.fire({
                    icon: 'warning',
                    title: 'Empty Package',
                    text: 'This package has no component tests configured yet.'
                });

                $(this).val('');

                return;
            }

            let categoryCode =
                mainRow.find('.category').val();

            let categoryTests =
                testsByCategory[categoryCode] || [];

            // Tag this row with a fresh token so its component rows can be
            // found and removed as a set if the selection changes again.
            let packageToken =
                'pkg_' + Date.now() + '_' + Math.random().toString(36).slice(2, 8);

            mainRow.attr('data-package-token', packageToken);

            let packageItemCodeSub =
                mainRow.find('.test').val();

            // The row the user actually selected the package on stays the
            // billed package line, at the package's own rate/discounts.
            populateTestRow(mainRow, testData);

            // Every component gets its own added row, at zero rate, so it
            // can be resulted individually without adding to the bill. The
            // components of a package are fixed by Test Detail Master
            // configuration, not something staff can swap out mid-invoice,
            // so both dropdowns on these rows are locked immediately.
            for (let i = 0; i < testData.components.length; i++) {

                addTestRow(false);

                let newRow =
                    $('#testTable tbody tr.mainRow:last');

                newRow.attr('data-package-owner', packageToken);

                // every component starts on the invoice's Test Date; each can be
                // changed in the "Item-wise Dates" window.
                setRowTestDate(newRow.find('.rowTestDate')[0], invoiceTestDateValue());

                // Marks this row as a package component, not a separately
                // billed line -- invoice print excludes it, only the
                // package row above prints. Still saved to invoice_details
                // like any other row, since Test Result Entry needs its
                // own row per component.
                newRow.find('.packageParentItemCodeSub')
                    .val(packageItemCodeSub);

                newRow.find('.category').val(categoryCode);

                buildTestDropdown(newRow.find('.test'), categoryTests);

                let componentTest =
                    newRow.find('.test');

                if (componentTest.find('option').filter(function () {
                    return $(this).val() === testData.components[i].item_code_sub;
                }).length === 0) {
                    componentTest.append(
                        $('<option>', {
                            value: testData.components[i].item_code_sub,
                            text: testData.components[i].item_description_sub
                        })
                    );
                }

                componentTest.val(testData.components[i].item_code_sub);

                populateTestRow(newRow, testData.components[i], true);

                newRow.find('.category').addClass('locked-category');
                newRow.find('.test').addClass('locked-test');

                newRow.next('.detailRow')
                    .find('.additionalDiscountPercent, .additionalDiscountAmount, .discountApprovedBy')
                    .addClass('locked-discount');

                // Component rows are still fully part of the submitted
                // form (Test Result Entry / test reports need their own
                // invoice_details row per component, unchanged) -- just no
                // longer shown on the invoice-creation screen, since
                // listing every sub-item there was more clutter than help;
                // only the package's own row needs to be visible here.
                let componentDetailRow =
                    newRow.next('.detailRow');

                newRow.hide();
                componentDetailRow.hide();
                componentDetailRow.next('.reasonRow').hide();
            }

            checkLastRowCompletion();
            calculateTotal();

            return;
        }

        if (!testData) {

            checkLastRowCompletion();
            calculateTotal();

            return;
        }

        populateTestRow(mainRow, testData);

        checkLastRowCompletion();
        calculateTotal();
    }

);



$(document).on(
    'change',
    '.doctorSelect',
    function () {

        let tr =
            $(this).closest('tr');

        /*
        |--------------------------------------------------------------------------
        | DENTAL MANUAL, NO PRESET RULE -- doctor is optional and, once
        | picked, the payment amount is typed by hand instead of being
        | filled from a data-payment attribute (there isn't one).
        |--------------------------------------------------------------------------
        */

        if ($(this).attr('data-manual-payment') === '1') {

            let hasDoctor = !!$(this).val();

            tr.find('.paymentValue')
                .prop('readonly', !hasDoctor);

            if (!hasDoctor) {
                tr.find('.paymentValue').val('');
            }

            return;
        }

        let selected =
            $(this).find(':selected');

        let payment =
            selected.data('payment') || 0;

        // A waiver (full or partial) belonged to the previous doctor's fee --
        // undo its amount reduction while the old figures are still in place,
        // then write the new doctor's fee.
        resetDoctorWaiver(tr);

        tr.find('.paymentValue')
            .val(payment);

        /*
        |--------------------------------------------------------------------------
        | MANUAL CATEGORY WITH A CONFIGURED doctor_test_payment_masters ROW --
        | that value is only a starting suggestion (it's part of the total
        | amount typed by hand for this line), so keep it editable rather
        | than locking it read-only like a normal preset test fee.
        |--------------------------------------------------------------------------
        */

        if ($(this).attr('data-editable-payment') === '1') {

            tr.find('.paymentValue').prop('readonly', false);
        }

        if ($(this).val()) {

            $(this)
                .removeClass('border border-danger');
        }

        /*
        |--------------------------------------------------------------------------
        | DOCTOR WAIVES PAYMENT -- only offered when there's a real preset
        | fee to waive. Changing the doctor resets any previous waiver on
        | this row (undoing its amount reduction first) rather than
        | silently carrying a stale waiver over to a different doctor/fee.
        |--------------------------------------------------------------------------
        */

        tr.find('.waiveDoctorPaymentWrap')
            .toggle(parseFloat(payment) > 0);

        // Re-enforce the doctor-payable floor against this newly-picked
        // doctor's fee -- a discount already applied to this line (e.g.
        // an auto-applied Std Discount) must never leave the patient's
        // amount below what's now owed to the doctor.
        tr.find('.standardDiscount').trigger('change');
    }
);

/*
|--------------------------------------------------------------------------
| DENTAL MANUAL PAYMENT TYPED BY HAND -- same doctor-payable floor as a
| preset fee, just entered manually (no data-payment attribute to read
| from for this category -- see the .doctorSelect handler above).
|--------------------------------------------------------------------------
*/

$(document).on(
    'input change',
    '.paymentValue',
    function () {

        $(this)
            .closest('tr')
            .find('.standardDiscount')
            .trigger('change');
    }
);

/*
|--------------------------------------------------------------------------
| DOCTOR WAIVES PAYMENT -- reduces the patient's amount for this line by
| exactly the doctor's scheduled fee (the relief comes out of what the
| doctor would have earned, not an extra clinic discount). Reversible.
|--------------------------------------------------------------------------
*/

/*
| Single place that applies/undoes a doctor-fee waiver on a line. The waived
| part is either the whole fee ("Doctor waives payment" ticked) or a typed
| partial amount (0 < amount < fee). In both cases:
|   - the patient's Amount drops by the waived part,
|   - the visible .paymentValue shows the NET still payable to the doctor,
|   - the doctor's real scheduled fee is stashed in
|     .paymentValue data('waived-actual-value') and swapped back in for
|     serialization by saveInvoice(),
|   - the pre-waiver amount is stashed in .amount data('pre-waiver-amount').
*/
function refreshDoctorWaiver(tr, quiet) {

    let amountInput = tr.find('.amount');
    let paymentValueInput = tr.find('.paymentValue');
    let partialInput = tr.find('.waivePartialAmount');
    let full = tr.find('.waiveDoctorPayment').is(':checked');

    let stash = paymentValueInput.data('waived-actual-value');
    let wasActive = stash !== undefined;

    let fee = wasActive
        ? (parseFloat(stash) || 0)
        : (parseFloat(paymentValueInput.val()) || 0);

    let base = amountInput.data('pre-waiver-amount');

    if (base === undefined) {
        base = parseFloat(amountInput.val()) || 0;
    }

    let waive = 0;

    if (full) {

        waive = fee;
        partialInput.val('').prop('disabled', true);

    } else {

        partialInput.prop('disabled', false);
        waive = parseFloat(partialInput.val()) || 0;

        if (waive < 0 || (waive > 0 && waive >= fee)) {

            if (!quiet && waive >= fee && fee > 0) {
                Swal.fire({
                    icon: 'warning',
                    title: 'Partial waiver too large',
                    text: 'A partial waiver must be less than the doctor\'s fee of ' +
                        fee.toFixed(2) + '. Tick "Doctor waives payment" to waive it fully.',
                    timer: 3500,
                    showConfirmButton: false
                });
            }

            partialInput.val('');
            waive = 0;
        }
    }

    if (waive > 0) {

        if (!wasActive) {
            amountInput.data('pre-waiver-amount', base);
            paymentValueInput.data('waived-actual-value', fee);
        }

        // The floor (see the discount handler) keeps the pre-waiver amount
        // >= the full fee for a partial waiver, so this can't go below the
        // net payable.
        amountInput.val(Math.max(0, base - waive));
        paymentValueInput.val(Math.round((fee - waive) * 100) / 100);

    } else if (wasActive) {

        paymentValueInput.val(fee);
        paymentValueInput.removeData('waived-actual-value');
        amountInput.val(base);
        amountInput.removeData('pre-waiver-amount');
    }

    calculateTotal();
}

// Clears any waiver on the row (restoring the pre-waiver amount) without
// recalculating from the doctor fee -- used when the doctor/test changes.
function resetDoctorWaiver(tr) {

    let amountInput = tr.find('.amount');
    let paymentValueInput = tr.find('.paymentValue');
    let base = amountInput.data('pre-waiver-amount');

    if (base !== undefined) {
        amountInput.val(base);
        amountInput.removeData('pre-waiver-amount');
    }

    paymentValueInput.removeData('waived-actual-value');
    tr.find('.waiveDoctorPayment').prop('checked', false);
    tr.find('.waivePartialAmount').val('').prop('disabled', false);
}

$(document).on('change', '.waiveDoctorPayment', function () {
    refreshDoctorWaiver($(this).closest('tr'));
});

// Live on every keypress so Gross/Due update instantly. While typing, an
// over-large value is just rejected silently; the warning is shown on blur.
$(document).on('input', '.waivePartialAmount', function () {
    refreshDoctorWaiver($(this).closest('tr'), true);
});

$(document).on('change', '.waivePartialAmount', function () {
    refreshDoctorWaiver($(this).closest('tr'));
});

/*
|--------------------------------------------------------------------------
| AMOUNT BECOMES RATE
|--------------------------------------------------------------------------
*/

$(document).on(
    "input change",
    ".standardDiscount, .additionalDiscountPercent, .additionalDiscountAmount",
    function () {

        // .standardDiscount now lives in the mainRow itself; the other two
        // fields still live in the collapsed detailRow -- resolve mainRow
        // accordingly depending on which field triggered this handler.
        let mainRow =
            $(this).hasClass('standardDiscount')
                ? $(this).closest('.mainRow')
                : $(this).closest('tr').prev('.mainRow');

        let detailRow =
            mainRow.next('.detailRow');

        let rate =
            parseFloat(
                mainRow.find('.rate').val()
            ) || 0;

        let standardDiscount =
            parseFloat(
                mainRow.find('.standardDiscount').val()
            ) || 0;

        let additionalPercent =
            parseFloat(
                detailRow.find('.additionalDiscountPercent').val()
            ) || 0;

        let additionalAmount =
            parseFloat(
                detailRow.find('.additionalDiscountAmount').val()
            ) || 0;

        let standardDiscountAmount =
            roundToNearestTen((rate * standardDiscount) / 100);

        let percentAmount =
            roundToNearestTen((rate * additionalPercent) / 100);

        let amount =
            rate
            - standardDiscountAmount
            - percentAmount
            - additionalAmount;

        amount = Math.max(0, amount);

        // The post-discount amount itself is also rounded to the nearest
        // multiple of 10 -- a safety net beyond rounding the discount
        // components above, since additionalDiscountAmount is a free-typed
        // flat figure that can land anywhere. The floor/waiver adjustments
        // below are hard business rules that take priority over this
        // cosmetic rounding, so they're applied after, not re-rounded.
        amount = roundToNearestTen(amount);

        // The doctor's payable for this item is fixed regardless of
        // discount, so the discount can never push the payable amount
        // below what's owed to the doctor -- mirrors the server-side
        // check in DiagnosticInvoiceController::store(). Exempted when the
        // doctor is waiving their fee for this line -- there the amount is
        // *expected* to drop below it, by exactly that fee.
        let isWaived =
            mainRow.find('.waiveDoctorPayment').is(':checked');

        // For a PARTIAL waiver .paymentValue shows the net, but the floor
        // must protect the full scheduled fee (the waiver then comes off on
        // top), so prefer the stashed real fee.
        let stashedFee =
            mainRow.find('.paymentValue').data('waived-actual-value');

        let partialWaive =
            isWaived ? 0 : (parseFloat(mainRow.find('.waivePartialAmount').val()) || 0);

        let doctorPayable =
            isWaived
                ? 0
                : (stashedFee !== undefined
                    ? (parseFloat(stashedFee) || 0)
                    : (parseFloat(mainRow.find('.paymentValue').val()) || 0));

        // rate <= 0 means a MANUAL-category line whose amount hasn't been
        // typed yet (picking a doctor/STAFF with a preset fee usually comes
        // first) -- there's no discount to police, so don't raise "Discount
        // Too High" or force the amount up to the fee. The server still
        // enforces amount >= payable on save.
        if (doctorPayable > 0 && rate > 0 && amount < doctorPayable) {

            amount = doctorPayable;

            Swal.fire({
                icon: 'warning',
                title: 'Discount Too High',
                text: 'The payable amount cannot go below the doctor\'s fixed payable of ' +
                    doctorPayable.toFixed(2) + '.',
                timer: 3000,
                showConfirmButton: false
            });
        }

        if (isWaived || (partialWaive > 0 && stashedFee !== undefined)) {

            // Keep the waived reduction applied on top of whatever the
            // discount fields just computed, and refresh the restore point
            // so unchecking later still gives back the right amount. The
            // visible .paymentValue reads 0 while waived (see the
            // .waiveDoctorPayment handler), so the real fee comes from the
            // stashed data attribute instead.
            let payment =
                isWaived
                    ? (parseFloat(stashedFee) || 0)
                    : partialWaive;

            mainRow.find('.amount').data('pre-waiver-amount', amount);

            amount = Math.max(0, amount - payment);
        }

        mainRow.find('.amount')
            .val(amount);

        calculateTotal();
    }
);

$(document).on(
    'change',
    '.discountApprovedBy',
    function () {

        if ($(this).val()) {

            $(this)
                .removeClass('border border-danger');
        }
    }
);
/*
|--------------------------------------------------------------------------
| DISCOUNT CHANGE
|--------------------------------------------------------------------------
*/



/*
|--------------------------------------------------------------------------
| TOTAL CALCULATION
|--------------------------------------------------------------------------
*/

// Save Invoice stays hidden until at least one row has a test picked --
// an invoice with no test items can't be saved anyway.
function toggleSaveInvoiceBtn() {

    let hasTest = $('#testTable tbody tr.mainRow .test').filter(function () {
        return $(this).val();
    }).length > 0;

    $('#saveInvoiceBtn').toggleClass('d-none', !hasTest);
}

$(document).on('change', '#testTable .test', toggleSaveInvoiceBtn);

function calculateTotal() {
    toggleSaveInvoiceBtn();

    let total = 0;

    let totalDiscount = 0;

    $(".amount").each(function () {

        total +=
            parseFloat(
                $(this).val()
            ) || 0;
    });

    $("#testTable tbody tr.mainRow").each(function () {

        let mainRow = $(this);

        let detailRow =
            mainRow.next('.detailRow');

        let rate =
            parseFloat(
                mainRow.find('.rate').val()
            ) || 0;

        let standard =
            parseFloat(
                mainRow.find('.standardDiscount').val()
            ) || 0;

        let addlPercent =
            parseFloat(
                detailRow.find('.additionalDiscountPercent').val()
            ) || 0;

        let addlAmount =
            parseFloat(
                detailRow.find('.additionalDiscountAmount').val()
            ) || 0;

        // Must mirror the per-line .amount calculation in the
        // standardDiscount/additionalDiscountPercent handler above (and
        // DiagnosticInvoiceController::roundToNearestTen() server-side) --
        // otherwise Gross Amount (summed from already-rounded .amount
        // fields) and Total Discount disagree by the rounding difference
        // whenever a percent discount doesn't land on an exact multiple of 10.
        totalDiscount +=
            roundToNearestTen((rate * standard) / 100)
            + roundToNearestTen((rate * addlPercent) / 100)
            + addlAmount;
    });

    $("#total_amount")
        .val(total);

    $("#discount")
        .val(totalDiscount);

    let paid =
        parseFloat(
            $("#paid_amount").val()
        ) || 0;

    if (paid > total) {

        Swal.fire({
            icon: 'warning',
            title: 'Invalid Paid Amount',
            text: 'Paid amount cannot be greater than Gross Amount.'
        });

        $('#paid_amount').val(total);

        paid = total;
    }



    $("#due_amount")
        .val(
            total - paid
        );
}
function resetInvoiceDetails() {

    // A previous patient's discount eligibility must never carry over to
    // the next one selected in the same session.
    window.isSeniorCitizen = false;
    window.isEmployeeMember = false;
    window.isInHousePatient = false;

    // Clear test rows
    $("#testTable tbody").html('');

    // Add one blank row
    addTestRow();

    // Clear payment section
    $("#total_amount").val(0);
    $("#discount").val(0);
    $("#paid_amount").val('');
    $("#due_amount").val(0);

    $("#payment_mode").val('Cash');
    togglePaymentReferenceField();

    $("#remarks").val('');
}
/*
|--------------------------------------------------------------------------
| PAID AMOUNT
|--------------------------------------------------------------------------
*/
$(document).on(
    "input change",
    ".amount",
    function () {

        // MANUAL categories have no catalogue rate -- .amount is readonly
        // for every other category (only ever set via JS, never by direct
        // typing, so this never fires for them). The amount typed by hand
        // here *is* the rate for this transaction; keep .rate in sync so
        // the doctor-payable floor check (fires when a doctor/staff amount
        // is entered, via the .standardDiscount change handler) recomputes
        // amount = rate - discounts against the real typed figure instead
        // of a blank rate -- otherwise it zeroes this field out.
        if (!$(this).prop('readonly')) {
            $(this).closest('tr').find('.rate').val($(this).val());
        }

        calculateTotal();
    }
);
$(document).on(
    "keyup change",
    "#paid_amount",
    function () {
        calculateTotal();
    }
);

/*
|--------------------------------------------------------------------------
| REVIEW & CONFIRM (OFFCANVAS) - CREATE MODE ONLY
|--------------------------------------------------------------------------
*/

function ageLabel(y, m) {
    if (String(y ?? '').trim() === '' && String(m ?? '').trim() === '') { return '-'; }
    y = parseInt(y, 10) || 0;
    m = parseInt(m, 10) || 0;
    var mo = m + (m === 1 ? ' Month' : ' Months');
    if (y === 0) { return mo; }
    return m > 0 ? y + (y === 1 ? ' Year ' : ' Years ') + mo : String(y);
}

function showConfirmOffcanvas() {

    $('#review-patient_id').text($('#patient_id').val() || '-');
    $('#review-patient_name').text($('#patient_name').val() || '-');
    $('#review-patient_age_gender').text(
        ageLabel($('#patient_age').val(), $('#patient_age_months').val()) + ' / ' + ($('#patient_gender').val() || '-')
    );
    $('#review-patient_mobile_no').text($('#patient_mobile_no').val() || '-');
    $('#review-test_date').text($('#test_date').val() || '-');
    $('#review-doctor_visit_id').text(
        $('#doctor_visit_id option:selected').text() || '-'
    );
    $('#review-referred_doctor').text($('#referred_doctor').val() || '-');

    let tbody = $('#reviewTestsBody');

    tbody.html('');

    $('#testTable tbody tr.mainRow').each(function () {

        let categoryText =
            $(this).find('.category option:selected').text() || '-';

        let testText =
            $(this).find('.test option:selected').text() || '-';

        let amount =
            parseFloat($(this).find('.amount').val()) || 0;

        tbody.append(
            '<tr>' +
            '<td>' + categoryText + '</td>' +
            '<td>' + testText + '</td>' +
            '<td class="text-end">' + amount.toFixed(2) + '</td>' +
            '</tr>'
        );
    });

    $('#review-total_amount').text(
        (parseFloat($('#total_amount').val()) || 0).toFixed(2)
    );
    $('#review-discount').text(
        (parseFloat($('#discount').val()) || 0).toFixed(2)
    );
    $('#review-paid_amount').text(
        (parseFloat($('#paid_amount').val()) || 0).toFixed(2)
    );
    $('#review-due_amount').text(
        (parseFloat($('#due_amount').val()) || 0).toFixed(2)
    );
    $('#review-payment_mode').text($('#payment_mode').val() || '-');
    $('#review-remarks').text($('#remarks').val() || '-');

    new bootstrap.Offcanvas(
        document.getElementById('confirmDiagnosticOffcanvas')
    ).show();
}

$('#btnBackToEditDiagnostic').on('click', function () {

    bootstrap.Offcanvas.getInstance(
        document.getElementById('confirmDiagnosticOffcanvas')
    )?.hide();
});

$('#btnConfirmSaveDiagnostic').on('click', function () {

    bootstrap.Offcanvas.getInstance(
        document.getElementById('confirmDiagnosticOffcanvas')
    )?.hide();

    saveInvoice();
});

/*
|--------------------------------------------------------------------------
| DOCTOR PAYMENT WAIVER (EDIT MODE - DUE PAYMENT SCREEN)
|--------------------------------------------------------------------------
*/

function getRowWaiveAmount(tr) {

    // A ticked "Waive all/rest" waives the line's whole unwaived fee;
    // otherwise a typed partial amount (capped just under that fee).
    let cb = tr.find('.waiveLine');

    if (!cb.length) {
        return 0;
    }

    let remaining = parseFloat(cb.data('payment-value')) || 0;

    if (cb.is(':checked')) {
        return remaining;
    }

    let partial = parseFloat(tr.find('.waivePartialLine').val()) || 0;

    return Math.min(Math.max(0, partial), remaining);
}

function getWaiverReduction() {

    let total = 0;

    $('.waiveLine').each(function () {
        total += getRowWaiveAmount($(this).closest('tr'));
    });

    return total;
}

// #total_amount / #due_amount are mutated in place as waive checkboxes are
// toggled, so their server-rendered starting values are stashed once (on
// first use) as the base every recompute works from -- otherwise a second
// toggle would reduce an already-reduced number instead of the original.
function getOriginalAmount(selector) {

    let el = $(selector);

    if (el.data('original') === undefined) {
        el.data('original', parseFloat(el.val()) || 0);
    }

    return el.data('original');
}

function getAdjustedDueAmount() {

    return parseFloat($('#due_amount').val()) || 0;
}

$(document).on('change input', '.waiveLine, .waivePartialLine', function () {

    let tr = $(this).closest('tr');

    // The two controls are alternatives: ticking the box clears the typed
    // amount, typing an amount un-ticks the box.
    if ($(this).hasClass('waiveLine') && $(this).is(':checked')) {
        tr.find('.waivePartialLine').val('');
    }

    if ($(this).hasClass('waivePartialLine')) {

        let remaining = parseFloat($(this).data('payment-value')) || 0;
        let typed = parseFloat($(this).val()) || 0;

        if (typed >= remaining && remaining > 0) {
            // Waiving all of it is the checkbox's job.
            $(this).val('');
            tr.find('.waiveLine').prop('checked', true);
            typed = 0;
        } else if (typed > 0) {
            tr.find('.waiveLine').prop('checked', false);
        }
    }

    // Reflect the waiver on this specific row too -- its own Amount and
    // Doctor Payment cells, not just the invoice-level totals -- so staff
    // can see exactly which line dropped and by how much.
    let payment = getRowWaiveAmount(tr);
    let rowAmount = tr.find('.amount');
    let rowDoctorPayment = tr.find('.rowDoctorPayment');

    if (rowAmount.data('original') === undefined) {
        rowAmount.data('original', parseFloat(String(rowAmount.val()).replace(/,/g, '')) || 0);
    }

    if (rowDoctorPayment.data('original') === undefined) {
        rowDoctorPayment.data('original', parseFloat(String(rowDoctorPayment.val()).replace(/,/g, '')) || 0);
    }

    rowAmount.val(
        Math.max(0, rowAmount.data('original') - payment).toFixed(2)
    );

    rowDoctorPayment.val(
        Math.max(0, rowDoctorPayment.data('original') - payment).toFixed(2)
    );

    let reduction = getWaiverReduction();

    let newTotal =
        Math.max(0, getOriginalAmount('#total_amount') - reduction);

    let newDue =
        Math.max(0, getOriginalAmount('#due_amount') - reduction);

    $('#total_amount').val(newTotal.toFixed(2));
    $('#due_amount').val(newDue.toFixed(2));
    $('#additional_paid_amount').val(newDue.toFixed(2));
});

/*
|--------------------------------------------------------------------------
| REVIEW & CONFIRM (OFFCANVAS) - PAY REST PAYMENT (EDIT MODE)
|--------------------------------------------------------------------------
*/

function showConfirmOffcanvasDuePayment() {

    $('#review-due-due_amount').text(
        getAdjustedDueAmount().toFixed(2)
    );
    $('#review-due-additional_paid_amount').text(
        (parseFloat($('#additional_paid_amount').val()) || 0).toFixed(2)
    );
    $('#review-due-payment_mode').text($('#payment_mode').val() || '-');
    $('#review-due-remarks').text($('#remarks').val() || '-');

    new bootstrap.Offcanvas(
        document.getElementById('confirmDuePaymentOffcanvas')
    ).show();
}

$('#btnBackToEditDuePayment').on('click', function () {

    bootstrap.Offcanvas.getInstance(
        document.getElementById('confirmDuePaymentOffcanvas')
    )?.hide();
});

/*
|--------------------------------------------------------------------------
| DOCTOR REPLACEMENT (EDIT MODE - DUE PAYMENT SCREEN)
|--------------------------------------------------------------------------
| Lets the operator swap the doctor originally selected for a test line at
| the point the remaining due amount is collected -- see
| DiagnosticInvoiceController::update()'s matching comment for why this
| exists and how the payable is recalculated. Reuses the exact same
| doctor-payments endpoint the invoice-creation screen's own doctor
| dropdown already calls, so "available doctors" always matches what's
| actually offered when the invoice was first raised.
|--------------------------------------------------------------------------
*/

function loadDoctorReplacementOptions(select) {

    let itemCodeSub = select.data('item-code-sub');
    let currentDoctorId = String(select.data('current-doctor-id'));

    $.get('/diagnostic-invoice/doctor-payments/' + itemCodeSub, function (rows) {

        $.each(rows, function (i, row) {

            // Already shown as the pre-selected "(current)" option.
            if (String(row.doctor_id) === currentDoctorId) {
                return;
            }

            select.append(
                `<option value="${row.doctor_id}" data-payment="${row.payment_value}">
                    ${row.doctor_name}
                </option>`
            );
        });
    }).fail(function (xhr) {

        console.error(
            'Doctor replacement options failed to load for ' + itemCodeSub,
            xhr.status,
            xhr.statusText
        );

        select.append(
            `<option value="${currentDoctorId}" disabled>
                (could not load other doctors - HTTP ${xhr.status})
            </option>`
        );
    });
}

$(document).on('change', '.changeDoctorSelect', function () {

    // Visual feedback only -- the server independently re-looks-up the new
    // doctor's rate rather than trusting this value, since this is
    // recalculating money, not just accepting a fresh line.
    let newPayment = $(this).find('option:selected').data('payment');

    $(this).closest('tr').find('.rowDoctorPayment').val(
        (parseFloat(newPayment) || 0).toFixed(2)
    );
});

console.log(
    'Doctor replacement init: editMode=' + window.editMode +
    ', selects=' + $('.changeDoctorSelect').length
);

if (window.editMode) {

    $('.changeDoctorSelect').each(function () {
        loadDoctorReplacementOptions($(this));
    });
}

$('#btnConfirmDuePayment').on('click', function () {

    // Guards against a double-click/double-tap firing saveInvoice() twice
    // before the offcanvas finishes hiding -- saveInvoice() only disables
    // #saveInvoiceBtn (the create-mode button), not this one, so without
    // this a second click here was free to fire a second, fully duplicate
    // due-payment request (seen in production: two identical
    // daily_transactions rows for the same payment).
    if ($(this).prop('disabled')) {
        return;
    }

    $(this).prop('disabled', true);

    bootstrap.Offcanvas.getInstance(
        document.getElementById('confirmDuePaymentOffcanvas')
    )?.hide();

    saveInvoice();
});

// Re-arm the confirm button once the offcanvas is dismissed (success
// navigates away; error/cancel both return here), so a genuine retry
// after a failed payment isn't permanently blocked.
$('#confirmDuePaymentOffcanvas').on('hidden.bs.offcanvas', function () {
    $('#btnConfirmDuePayment').prop('disabled', false);
});

/*
|--------------------------------------------------------------------------
| SAVE / UPDATE
|--------------------------------------------------------------------------
*/
// True while a save is on its way. #btnConfirmSaveDiagnostic stays clickable
// while its panel slides shut, so a double-click reaches saveInvoice() twice.
let savingInvoice = false;

function saveInvoice() {

    if (savingInvoice) {
        return;
    }

    savingInvoice = true;

    let url;

    if (
        typeof window.editMode !== 'undefined' &&
        window.editMode === true
    ) {

        url =
            "/diagnostic-invoice/update/" +
            window.invoiceId;

    } else {

        url =
            "/diagnostic-invoice/store";
    }
    $('#saveInvoiceBtn')
        .prop('disabled', true)
        .text('Saving...');

    // Waived rows show 0 in .paymentValue for the operator's benefit, but
    // the doctor's real scheduled fee must still be what's submitted (kept
    // in the DB for record-keeping) -- swap the true figure back in just
    // for serialization, then restore the 0 display afterwards.
    let waivedFields = [];

    $('.paymentValue').each(function () {

        let actual = $(this).data('waived-actual-value');

        if (actual !== undefined) {
            waivedFields.push({ field: $(this), shown: $(this).val() });
            $(this).val(actual);
        }
    });

    let formData = $("#invoiceForm").serialize();

    waivedFields.forEach(function (w) {
        w.field.val(w.shown);
    });

    $.ajax({

        url: url,

        type: "POST",

        data: formData,

        success: function (response) {

            console.log(response);
            $('#saveInvoiceBtn')
                .prop('disabled', false)
                .text('Save Invoice');
            Swal.fire({
                icon: "success",
                title: "Success",
                text: response.message,
                confirmButtonText: "OK"
            }).then(() => {

                if (response.invoice_id) {

                    window.open(
                        '/diagnostic-invoice/print/' + response.invoice_id,
                        '_blank'
                    );
                }

                window.location.href = "/diagnostic-invoice/create";

            });
        },

        error: function (xhr) {

            savingInvoice = false;

            console.log(xhr);
            $('#saveInvoiceBtn')
                .prop('disabled', false)
                .text('Save Invoice');
            Swal.fire({
                icon: "error",
                title: "Error",
                text:
                    xhr.responseJSON?.message ||
                    xhr.responseText
            });
        }
    });
}
$(document).on(
    "submit",
    "#invoiceForm",
    function (e) {

        e.preventDefault();

        /*
        |--------------------------------------------------------------------------
        | EDIT MODE - DUE PAYMENT COLLECTION
        |--------------------------------------------------------------------------
        */
        if (window.editMode === true) {

            let dueAmount =
                getAdjustedDueAmount();

            let additionalPaid =
                parseFloat($('#additional_paid_amount').val()) || 0;

            let paymentEditCount =
                parseInt($('#payment_edit_count').val()) || 0;

            /*
|--------------------------------------------------------------------------
| NON-PATHOLOGY RULE
|--------------------------------------------------------------------------
*/

            if (
                !window.isPathology &&
                !window.allowPaymentReentry &&
                paymentEditCount === 0 &&
                additionalPaid !== dueAmount
            ) {

                Swal.fire({
                    icon: 'warning',
                    title: 'Invalid Amount',
                    text: 'Payment must clear the entire Due Amount.'
                });

                return;
            }

            if (additionalPaid <= 0 && dueAmount > 0) {

                Swal.fire({
                    icon: 'warning',
                    title: 'Enter Payment Amount',
                    text: 'Please enter the amount received.'
                });

                return;
            }

            if (additionalPaid > dueAmount) {

                Swal.fire({
                    icon: 'warning',
                    title: 'Invalid Amount',
                    text: 'Payment amount cannot exceed Due Amount.'
                });

                return;
            }

            /*
            |--------------------------------------------------------------------------
            | FIRST DUE PAYMENT
            |--------------------------------------------------------------------------
            */
            /*
|--------------------------------------------------------------------------
| PATHOLOGY - FIRST DUE PAYMENT
|--------------------------------------------------------------------------
*/

            if (
                window.isPathology &&
                paymentEditCount === 0 &&
                additionalPaid > dueAmount
            ) {

                Swal.fire({
                    icon: 'warning',
                    title: 'Invalid Amount',
                    text: 'Payment cannot exceed Due Amount.'
                });

                return;
            }

            /*
            |--------------------------------------------------------------------------
            | FINAL DUE PAYMENT
            |--------------------------------------------------------------------------
            */
            if (
                window.isPathology &&
                paymentEditCount === 1 &&
                additionalPaid !== dueAmount
            ) {

                Swal.fire({
                    icon: 'warning',
                    title: 'Invalid Amount',
                    text: 'Final payment must clear the entire Due Amount.'
                });

                return;
            }
            if (
                !window.isPathology &&
                paymentEditCount >= 1
            ) {

                Swal.fire({
                    icon: 'warning',
                    title: 'Payment Complete',
                    text: 'Phase 2 payment is not allowed for this category.'
                });

                return;
            }
            showConfirmOffcanvasDuePayment();

            return;
        }

        /*
        |--------------------------------------------------------------------------
        | CREATE MODE
        |--------------------------------------------------------------------------
        */

        let testSelected = false;

        $('#testTable tbody tr').each(function () {

            let testCode =
                $(this)
                    .find('.test')
                    .val();

            if (
                testCode &&
                testCode !== ''
            ) {

                testSelected = true;

                return false;
            }
        });

        if (!testSelected) {

            Swal.fire({
                icon: 'warning',
                title: 'No Test Selected',
                text: 'Please select at least one diagnostic test before saving.'
            });

            return;
        }
        let invalidRowNo = null;

        $('#testTable tbody tr.mainRow').each(function (index) {

            let category =
                $(this).find('.category').val();

            let test =
                $(this).find('.test').val();

            if (
                category &&
                category !== '' &&
                (!test || test === '')
            ) {

                invalidRowNo = index + 1;

                return false;
            }
        });

        if (invalidRowNo !== null) {

            Swal.fire({
                icon: 'warning',
                title: 'Incomplete Test Details',
                text:
                    'Test Name is required in Row ' +
                    invalidRowNo
            });

            return;
        }
        let grossAmount =
            parseFloat($('#total_amount').val()) || 0;

        if (grossAmount <= 0) {

            Swal.fire({
                icon: 'warning',
                title: 'Invalid Amount',
                text: 'Please select at least one valid test.'
            });

            return;
        }

        let paidAmount =
            parseFloat($('#paid_amount').val()) || 0;

        let totalDoctorPayment = 0;

        $('.paymentValue').each(function () {

            // A waived line has nothing to protect here -- exclude it,
            // same as the server-side sum in store().
            let isWaived =
                $(this).closest('tr').find('.waiveDoctorPayment').is(':checked');

            if (isWaived) {
                return;
            }

            totalDoctorPayment +=
                parseFloat($(this).val()) || 0;
        });

        let maxPartialPayment =
            grossAmount - totalDoctorPayment;

        /*
        |--------------------------------------------------------------------------
        | DOCTOR PAYMENT PROTECTION
        |--------------------------------------------------------------------------
        |
        | If part payment is made and doctor payment exists,
        | patient cannot pay more than:
        | Gross Amount - Doctor Payment
        |
        | Full payment is always allowed.
        |--------------------------------------------------------------------------
        */

        if (
            totalDoctorPayment > 0 &&
            paidAmount < grossAmount &&
            paidAmount > maxPartialPayment
        ) {

            Swal.fire({
                icon: 'warning',
                title: 'Invalid Part Payment',
                html:
                    'Maximum allowed part payment is <b>' +
                    maxPartialPayment.toFixed(2) +
                    '</b><br><br>' +
                    'Gross Amount : ' +
                    grossAmount.toFixed(2) +
                    '<br>' +
                    'Doctor Payment : ' +
                    totalDoctorPayment.toFixed(2)
            });

            return;
        }

        if (paidAmount > grossAmount) {

            Swal.fire({
                icon: 'warning',
                title: 'Invalid Paid Amount',
                text: 'Paid amount cannot be greater than Gross Amount.'
            });

            return;
        }
        let approvalMissing = false;

        $('#testTable tbody tr.mainRow').each(function () {

            let mainRow = $(this);

            let detailRow =
                mainRow.next('.detailRow');

            let addlPercent =
                parseFloat(
                    detailRow.find('.additionalDiscountPercent').val()
                ) || 0;

            let addlAmount =
                parseFloat(
                    detailRow.find('.additionalDiscountAmount').val()
                ) || 0;

            let approvedBy =
                detailRow.find('.discountApprovedBy').val();

            if (
                (addlPercent > 0 || addlAmount > 0)
                &&
                (!approvedBy || approvedBy === '')
            ) {

                approvalMissing = true;

                detailRow.show();

                mainRow
                    .find('.toggleDetails')
                    .text('▲');

                return false;
            }
        });

        if (approvalMissing) {

            Swal.fire({
                icon: 'warning',
                title: 'Approval Required',
                text: 'Select Approved By when Additional Discount is entered.'
            });

            return;
        }
        let doctorMissing = false;

        $('#testTable tbody tr.mainRow').each(function () {

            let mainRow = $(this);

            let doctorDropdown =
                mainRow.find('.doctorSelect');

            let doctorCount =
                doctorDropdown.find('option').length;

            let selectedDoctor =
                doctorDropdown.val();

            /*
            |--------------------------------------------------------------------------
            | If doctor list exists, selection is mandatory -- EXCEPT the
            | Dental Manual "no preset rule" fallback list
            | (data-manual-payment="1", see loadDentalDoctorsForRow()),
            | which is offered but always optional.
            |--------------------------------------------------------------------------
            */

            if (
                doctorDropdown.attr('data-manual-payment') === '1'
            ) {

                return;
            }

            if (
                doctorCount > 1 &&
                (!selectedDoctor || selectedDoctor === '')
            ) {

                doctorMissing = true;

                return false;
            }
        });

        if (doctorMissing) {

            Swal.fire({
                icon: 'warning',
                title: 'Doctor Selection Required',
                text: 'Please select a Doctor for all tests having doctor payment rules.'
            });

            return;
        }
        /*
        |--------------------------------------------------------------------------
        | STAFF WITH ZERO DOCTOR PAYMENT WARNING
        |--------------------------------------------------------------------------
        | STAFF has no fixed rate -- the operator types the doctor payment per
        | line, and a forgotten entry silently saves as 0. Ask for explicit
        | confirmation (tick "Waive doctor payment" if 0 is intended).
        */
        let staffZeroTests = [];

        $('#testTable tbody tr.mainRow').each(function () {

            let mainRow = $(this);

            let doctorText = $.trim(
                mainRow.find('.doctorSelect option:selected').text()
            ).toUpperCase();

            if (!/\bSTAFF\b/.test(doctorText)) {
                return;
            }

            if (mainRow.find('.waiveDoctorPayment').is(':checked')) {
                return;
            }

            let payment =
                parseFloat(mainRow.find('.paymentValue').val()) || 0;

            if (payment <= 0) {
                staffZeroTests.push(
                    $.trim(mainRow.find('input[name$="[test_name]"]').val()) ||
                    'a test'
                );
            }
        });

        let proceedToSave = function () {

            if (paidAmount === 0) {

                Swal.fire({
                    icon: 'warning',
                    title: 'Paid Amount is Zero',
                    text: 'Do you want to continue and save this invoice?',
                    showCancelButton: true,
                    confirmButtonText: 'Yes, Save',
                    cancelButtonText: 'No'
                }).then((result) => {

                    if (result.isConfirmed) {

                        showConfirmOffcanvas();
                    }
                });

                return;
            }

            showConfirmOffcanvas();
        };

        if (staffZeroTests.length > 0) {

            Swal.fire({
                icon: 'warning',
                title: 'Doctor Payment is Zero',
                html:
                    'Doctor <b>STAFF</b> is selected but the doctor payment is <b>0</b> for:<br><br>' +
                    $('<div>').text(staffZeroTests.join(', ')).html() +
                    '<br><br>Is this correct? If no doctor payment is due, tick ' +
                    '<b>Waive doctor payment</b>; otherwise enter the amount.',
                showCancelButton: true,
                confirmButtonText: 'Yes, 0 is correct',
                cancelButtonText: 'Go back and enter'
            }).then((result) => {

                if (result.isConfirmed) {

                    proceedToSave();
                }
            });

            return;
        }

        proceedToSave();
    }
);

$(document).on(
    "input change",
    ".additionalDiscountPercent, .additionalDiscountAmount",
    function () {

        let detailRow =
            $(this).closest('tr');

        let addlPercent =
            parseFloat(
                detailRow.find('.additionalDiscountPercent').val()
            ) || 0;

        let addlAmount =
            parseFloat(
                detailRow.find('.additionalDiscountAmount').val()
            ) || 0;

        let approved =
            detailRow.find('.discountApprovedBy');

        if (addlPercent > 0 || addlAmount > 0) {

            approved.prop('required', true);

            approved.addClass('border border-danger');

        } else {

            approved.prop('required', false);

            approved.removeClass('border border-danger');
        }
    }
);
/*
|--------------------------------------------------------------------------
| DELETE
|--------------------------------------------------------------------------
*/

$(document).on(
    "click",
    ".deleteBtn",
    function () {
        

        

        let id = $(this).data('id');

        let invoiceNo = $(this).data('invoice');

        let patientName = $(this).data('patient');

        let refundAmount = $(this).data('refund') || 0;



        Swal.fire({
            title: 'Cancel Invoice?',
            html:
                '<b>Invoice No:</b> ' + invoiceNo + '<br>' +
                '<b>Patient Name:</b> ' + patientName + '<br>' +
                '<b>Refund Amount:</b> ₹ ' + refundAmount + '<br><br>' +
                'Refund transaction will be generated.',
            icon: 'warning',
            input: 'textarea',
            inputLabel: 'Reason for cancellation',
            inputPlaceholder: 'Why is this invoice being cancelled?',
            inputValidator: (value) => {
                if (!value || !value.trim()) {
                    return 'Please enter a reason for cancellation.';
                }
            },
            showCancelButton: true,
            confirmButtonText: 'Yes, Cancel Invoice',
            cancelButtonText: 'No'
        }).then((result) => {

            if (result.isConfirmed) {
                $.ajax({

                    url:
                        '/diagnostic-invoice/delete/' +
                        id,

                    type:
                        'DELETE',

                    data:
                    {
                        _token:
                            $('meta[name="csrf-token"]')
                                .attr('content'),

                        reason: result.value
                    },

                    success:
                        function (response) {
                            Swal.fire({

                                icon:
                                    response.status ? 'success' : 'error',

                                title:
                                    response.status ? 'Success' : 'Error',

                                text:
                                    response.message
                            });

                            if (response.status) {
                                loadInvoices();
                            }
                        },

                    error:
                        function (xhr) {
                            Swal.fire({

                                icon:
                                    'error',

                                title:
                                    'Error',

                                text:
                                    xhr.responseJSON?.message ||
                                    'Unable to cancel invoice.'
                            });
                        }
                });
            }
        });
    }
);

// Admin-only, edit page: reopens the due amount by reversing whichever
// payment was collected most recently on this invoice (see
// DiagnosticInvoiceController::markPaymentFailed()) -- a bounced UPI/card
// transaction, or any other payment discovered to have failed after the
// fact. The invoice itself is never cancelled, only its payment state.
$(document).on('click', '#markPaymentFailedBtn', function () {

    let id = $(this).data('id');

    Swal.fire({
        title: 'Mark Payment Failed?',
        html: 'Reopens the due amount for this invoice\'s most recently collected payment and reverses that transaction. This does not cancel the invoice.',
        icon: 'warning',
        input: 'textarea',
        inputLabel: 'Reason',
        inputPlaceholder: 'Why did this payment fail? (e.g. UPI transaction bounced)',
        inputValidator: (value) => {
            if (!value || !value.trim()) {
                return 'Please enter a reason.';
            }
        },
        showCancelButton: true,
        confirmButtonText: 'Yes, Mark Failed',
        cancelButtonText: 'No'
    }).then((result) => {

        if (!result.isConfirmed) {
            return;
        }

        $.ajax({
            url: '/diagnostic-invoice/' + id + '/mark-payment-failed',
            type: 'POST',
            data: {
                _token: $('meta[name="csrf-token"]').attr('content'),
                reason: result.value
            },
            success: function (response) {
                Swal.fire({
                    icon: response.status ? 'success' : 'error',
                    title: response.status ? 'Success' : 'Error',
                    text: response.message
                }).then(() => {
                    if (response.status) {
                        window.location.reload();
                    }
                });
            },
            error: function (xhr) {
                Swal.fire({
                    icon: 'error',
                    title: 'Error',
                    text: xhr.responseJSON?.message || 'Unable to mark payment as failed.'
                });
            }
        });
    });
});

$(document).on('click', '#searchPatient', function () {
    resetInvoiceDetails();
    $('#discountMessage').html('');
    $('#patientSection').hide();
    $('#patientSearchResult').hide();


    $('#patient_id').val('');
    disableInvoiceSection();
    $('#patient_name').val('');
    $('#patient_age').val('');
    $('#patient_age_months').val('');

    $('#patient_gender').val('');

    $('#generatePatientIdBtn').hide();
    $('#formActionButtons').show();

    $('#invoiceSection').hide();
    let mobile =
        $('#search_mobile_no')
            .val()
            .trim();
    if (!/^[1-9][0-9]{9}$/.test(mobile)) {

        Swal.fire({
            icon: 'warning',
            title: 'Enter valid 10 digit mobile number',
            text: 'Mobile number must be exactly 10 digits and cannot start with 0'
        });

        return;
    }
    if (mobile === '') {

        Swal.fire({
            icon: 'warning',
            title: 'Enter Mobile Number'
        });

        return;
    }

    $('#patient_mobile_no')
        .val(mobile);

    $.post(
        '/diagnostic-invoice/search-patient',
        {
            _token:
                $('meta[name="csrf-token"]').attr('content'),
            mobile_no: mobile
        },
        function (response) {

            $('#patientSection').show();
            $('#patientSearchResult').show();

            if (response.patients.length > 0) {
                $('#addNewPatientContainer').show();
               

                $('#patientListBody').html('');

                // Kept so picking a row fills the form without another
                // round trip (and another patients query) to the server.
                window.searchedPatients = {};

                $.each(response.patients, function (i, row) {

                    window.searchedPatients[row.patient_id] = row;

                                    $('#patientListBody').append(`

                        <tr
                            class="patientRow ${i % 2 === 0 ? 'table-light' : 'table-info'}"
                            tabindex="0"
                            data-patient-id="${row.patient_id}">

                            <td class="text-center">
                                ✓
                            </td>

                            <td>
                                ${row.patient_id}
                            </td>

                            <td>
                                <strong>
                                ${row.patient_name}
                                </strong>
                            </td>

                            <td class="text-center">
                                ${row.age_display ?? row.age ?? ''}
                            </td>

                            <td>
                                ${row.gender ?? ''}
                            </td>

                            <td>

                                <label class="me-3">

                                    <input
                                        type="checkbox"
                                        class="form-check-input addMobile"
                                        data-patient-id="${row.patient_id}">

                                    Add Another Mobile

                                </label>

                                <label class="me-3">

                                    <input
                                        type="checkbox"
                                        class="form-check-input changePrimaryMobile"
                                        data-patient-id="${row.patient_id}">

                                    Change Primary Mobile

                                </label>

                                <label>

                                    <input
                                        type="checkbox"
                                        class="form-check-input deactivatePatient"
                                        data-patient-id="${row.patient_id}">

                                    Deactivate

                                </label>

                            </td>

                        </tr>

                    `);

                });

                $('#patientSearchResult').show();



                $('#patientSearchResult').show();

                $('#search_mobile_no').data('searched-mobile', mobile);
            }
            else {

                Swal.fire({
                    icon: 'question',
                    title: 'Mobile Number Not Found',
                    text: 'Do you want to create a new Patient ID?',
                    showCancelButton: true,
                    confirmButtonText: 'Yes',
                    cancelButtonText: 'No'
                }).then((result) => {

                    if (result.isConfirmed) {

                        $('#addNewPatientContainer').hide();

                        $('#patientSection').show();

                        $('#patientSearchResult').hide();

                        $('#patient_id').val('');

                        disableInvoiceSection();

                        $('#patient_name')
                            .val('')
                            .prop('readonly', false);

                        $('#patient_age, #patient_age_months')
                            .val('')
                            .prop('readonly', false);

                        $('#patient_gender')
                            .val('')
                            .prop('disabled', false);

                        $('#generatePatientIdBtn')
                            .show();

                        $('#formActionButtons').hide();

                        $('#patient_name').focus();

                    } else {

                        $('#patientSection').hide();
                        $('#patientSearchResult').hide();

                        $('#patient_id').val('');
                        $('#patient_name').val('');
                        $('#patient_age').val('');
                        $('#patient_age_months').val('');
                        $('#patient_gender').val('');

                        disableInvoiceSection();
                    }
                });
            }
        }
    );
});
$(document).on('input', '#search_mobile_no', function () {

    this.value = this.value.replace(/\D/g, '');

    if (this.value.length > 10) {
        this.value = this.value.substring(0, 10);
    }
});
/*
|--------------------------------------------------------------------------
| MOBILE NUMBER VALIDATION + TAB SEARCH
|--------------------------------------------------------------------------
*/

$(document).on('keydown', '#search_mobile_no', function (e) {

    if (e.key === 'Tab' || e.key === 'Enter') {

        let mobile = $(this).val().trim();

        // Patient list already showing for this same number (e.g. searched
        // with Enter) -- Tab moves into the list instead of searching again,
        // so the patient can be picked with Up/Down + Enter.
        let firstRow = $('#patientListBody .patientRow:first');

        if (
            e.key === 'Tab'
            && !e.shiftKey
            && firstRow.length
            && $('#patientSearchResult').is(':visible')
            && $(this).data('searched-mobile') === mobile
        ) {
            e.preventDefault();
            firstRow.trigger('focus');
            return;
        }

        if (!/^[1-9][0-9]{9}$/.test(mobile)) {

            e.preventDefault();

            Swal.fire({
                icon: 'warning',
                title: 'Enter valid 10 digit mobile number',
                text: 'Mobile number cannot start with 0'
            });

            return false;
        }

        e.preventDefault();

        $('#searchPatient').trigger('click');
    }
});


$(document).on(
    'click',
    '#addNewPatientForMobile',
    function () {

        $('#patientSearchResult').hide();

        $('#patientSection').show();

        $('#patient_id').val('');

        $('#patient_name')
            .val('')
            .prop('readonly', false);

        $('#patient_age, #patient_age_months')
            .val('')
            .prop('readonly', false);

        $('#patient_gender')
            .val('')
            .prop('disabled', false);

        $('#generatePatientIdBtn')
            .show();

        $('#formActionButtons').hide();

        disableInvoiceSection();

        $('#patient_name').focus();
    }
);
// Keyboard selection in the patient list: Up/Down moves between patients,
// Enter picks the focused one (same as clicking it). Keys pressed on the
// row's own checkboxes are left alone.
$(document).on('keydown', '.patientRow', function (e) {

    if (e.target !== this) return;

    if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {

        e.preventDefault();

        let target = e.key === 'ArrowDown'
            ? $(this).nextAll('.patientRow:first')
            : $(this).prevAll('.patientRow:first');

        if (target.length) target.trigger('focus');

    } else if (e.key === 'Enter') {

        e.preventDefault();
        $(this).trigger('click');
    }
});

$(document).on(
    'click',
    '.patientRow',
    function () {

        let patientId =
            $(this).data('patient-id');

        resetInvoiceDetails();

        // Search results already carry everything needed (patient fields +
        // discount eligibility). The server round trips remain only as a
        // fallback if the row somehow isn't in the cached results.
        let cached = (window.searchedPatients || {})[patientId];

        let fillPatient = function (p, discount) {

                $('#patient_id')
                    .val(p.patient_id);
                loadPatientDoctorVisits(patientId);

                $('#patient_name')
                    .val(p.patient_name)
                    .prop('readonly', true);

                $('#patient_age').val(p.age_years_now ?? p.age ?? '');
                    $('#patient_age_months').val(p.age_years_now == null ? '' : (p.age_months_now ?? 0));

                $('#patient_gender')
                    .val(p.gender)
                    .prop('disabled', false);

                $('#generatePatientIdBtn')
                    .hide();

                $('#formActionButtons').show();

                $('#patientSearchResult')
                    .hide();

                enableInvoiceSection();

                if (discount.messages && discount.messages.length > 0) {

                    $('#discountMessage').html(
                        discount.messages.join(' | ')
                    );

                } else {

                    $('#discountMessage').html(
                        'Patient is not eligible for any standard discount.'
                    );
                }

                window.isEmployeeMember = discount.is_member;
                window.isSeniorCitizen = parseInt(p.age_years_now ?? p.age) >= 60;
        };

        if (cached && cached.discount_messages !== undefined) {

            fillPatient(cached, {
                messages: cached.discount_messages,
                is_member: cached.is_member
            });

            return;
        }

        $.get(
            '/diagnostic-invoice/get-patient/' + patientId,
            function (response) {

                let p = response.patient;

                $.get(
                    '/diagnostic-invoice/patient-discount/' + patientId,
                    function (d) {
                        fillPatient(p, d);
                    }
                );
            }
        );
    }
);

$(document).on(
    'click',
    '.addMobile, .changePrimaryMobile, .deactivatePatient',
    function (e) {

        e.stopPropagation();

    }
);

$(document).on(
    'change',
    '.addMobile',
    async function () {

        let patientId =
            $(this).data('patient-id');

        let checkbox =
            $(this);

        const result = await Swal.fire({

            title: 'Add Mobile Number',

            html: `
                <input
                    id="newMobile"
                    class="swal2-input"
                    placeholder="Enter mobile number"
                    maxlength="15">
            `,

            icon: 'info',

            showCancelButton: true,

            confirmButtonText: 'Save',

            cancelButtonText: 'Cancel',

            preConfirm: () => {

                const mobile =
                    document.getElementById('newMobile').value;

                if (!mobile) {

                    Swal.showValidationMessage(
                        'Mobile number is required'
                    );

                    return false;
                }

                return mobile;
            }
        });

        if (!result.isConfirmed) {

            checkbox.prop(
                'checked',
                false
            );

            return;
        }

        $.post(
            '/patient/add-mobile',
            {
                _token:
                    $('meta[name="csrf-token"]').attr('content'),

                patient_id:
                    patientId,

                mobile_no:
                    result.value
            },

            function (response) {

                Swal.fire({

                    icon:
                        response.status
                            ? 'success'
                            : 'error',

                    title:
                        response.status
                            ? 'Success'
                            : 'Error',

                    text:
                        response.message
                });

                checkbox.prop(
                    'checked',
                    false
                );
            }
        );
    }
);

$(document).on(
    'change',
    '.changePrimaryMobile',
    async function () {

        let patientId =
            $(this).data('patient-id');

        let checkbox =
            $(this);

        const result = await Swal.fire({

            title: 'Change Primary Mobile Number',

            html: `
                <input
                    id="newPrimaryMobile"
                    class="swal2-input"
                    placeholder="Enter new primary mobile number"
                    maxlength="10">
            `,

            icon: 'warning',

            showCancelButton: true,

            confirmButtonText: 'Change',

            cancelButtonText: 'Cancel',

            preConfirm: () => {

                const mobile =
                    document.getElementById('newPrimaryMobile').value.trim();

                if (!/^[1-9][0-9]{9}$/.test(mobile)) {

                    Swal.showValidationMessage(
                        'Enter a valid 10 digit mobile number (cannot start with 0)'
                    );

                    return false;
                }

                return mobile;
            }
        });

        if (!result.isConfirmed) {

            checkbox.prop(
                'checked',
                false
            );

            return;
        }

        $.post(
            '/patient/change-primary-mobile',
            {
                _token:
                    $('meta[name="csrf-token"]').attr('content'),

                patient_id:
                    patientId,

                mobile_no:
                    result.value
            },

            function (response) {

                Swal.fire({

                    icon:
                        response.status
                            ? 'success'
                            : 'error',

                    title:
                        response.status
                            ? 'Success'
                            : 'Error',

                    text:
                        response.message
                });

                checkbox.prop(
                    'checked',
                    false
                );
            }

        ).fail(function (xhr) {

            Swal.fire({
                icon: 'error',
                title: 'Error',
                text: xhr.responseJSON?.message
                    ?? 'Could not change the primary mobile number.'
            });

            checkbox.prop(
                'checked',
                false
            );
        });
    }
);

$(document).on(
    'change',
    '.deactivatePatient',
    function () {

        let patientId =
            $(this).data('patient-id');

        let checkbox =
            $(this);

        Swal.fire({

            title:
                'Deactivate Patient?',

            icon:
                'warning',

            showCancelButton:
                true

        }).then((result) => {

            if (
                result.isConfirmed
            ) {

                $.post(
                    '/patient/deactivate',

                    {
                        _token:
                            $('meta[name="csrf-token"]').attr('content'),

                        patient_id:
                            patientId
                    },

                    function (response) {

                        Swal.fire(
                            'Success',
                            response.message,
                            'success'
                        );

                        $('#searchPatient')
                            .click();
                    }
                );

            } else {

                checkbox.prop(
                    'checked',
                    false
                );
            }
        });
    }
);


$(document).on(
    'click',
    '#generatePatientIdBtn',
    function () {

        if (
            $('#patient_name').val().trim() === '' ||
            ($('#patient_age').val().trim() === '' && $('#patient_age_months').val().trim() === '') ||
            $('#patient_gender').val() === ''
        ) {

            Swal.fire({
                icon: 'warning',
                title: 'Enter Name, Age and Gender'
            });

            return;
        }

        $.get(
            '/patient/generate-id',
            {
                mobile_no:
                    $('#patient_mobile_no').val(),

                patient_name:
                    $('#patient_name').val()
            },
            function (response) {

                $('#patient_id')
                    .val(response.patient_id);

                // Same mobile + name already has an ID -- it is reused, and
                // the age/gender typed here are saved onto it below.
                if (response.existing) {
                    Swal.fire({
                        icon: 'info',
                        title: 'Existing patient',
                        text: $('#patient_name').val() + ' is already registered on this mobile number as ' +
                            response.patient_id + '. That ID will be used and the age/gender updated.'
                    });
                }

                enableInvoiceSection();

                $('#generatePatientIdBtn')
                    .hide();

                $('#formActionButtons').show();

                $('#invoiceSection')
                    .show();

                // SAVE PATIENT IMMEDIATELY

                $.ajax({

                    url: '/diagnostic-invoice/save-patient',

                    type: 'POST',

                    data: {

                        _token:
                            $('meta[name="csrf-token"]').attr('content'),

                        patient_id:
                            response.patient_id,

                        patient_name:
                            $('#patient_name').val(),

                        mobile_no:
                            $('#patient_mobile_no').val(),

                        age:
                            $('#patient_age').val(),


                        age_months:

                            $('#patient_age_months').val(),

                        gender:
                            $('#patient_gender').val()
                    },

                    success: function (r) {

                        console.log(
                            'SAVE PATIENT SUCCESS',
                            r
                        );

                      //  alert('Patient Saved');

                        $.ajax({

                            url: '/diagnostic-invoice/new-patient-discount',

                            type: 'POST',

                            data: {

                                _token:
                                    $('meta[name="csrf-token"]').attr('content'),

                                age:
                                    $('#patient_age').val(),


                                age_months:

                                    $('#patient_age_months').val(),

                                mobile_no:
                                    $('#patient_mobile_no').val(),

                                patient_name:
                                    $('#patient_name').val()
                            },

                            success: function (d) {

                                if (
                                    d.messages &&
                                    d.messages.length > 0
                                ) {

                                    $('#discountMessage').html(
                                        d.messages.join(' | ')
                                    );

                                } else {

                                    $('#discountMessage').html(
                                        'Patient is not eligible for any standard discount.'
                                    );
                                }

                                window.isEmployeeMember =
                                    d.is_member;

                                window.isSeniorCitizen =
                                    parseInt($('#patient_age').val()) >= 60;
                            },

                            error: function (xhr) {

                                alert(
                                    'DISCOUNT ERROR: ' +
                                    xhr.status
                                );

                                console.log(xhr.responseText);
                            }
                        });
                    },

                    error: function (xhr) {

                        console.log(
                            'SAVE PATIENT ERROR'
                        );

                        console.log(xhr);

                        alert(xhr.responseText);
                    }
                });
            }
        );
    }
);

/*
|--------------------------------------------------------------------------
| AGE EDITED ON AN EXISTING PATIENT -- an existing patient's Age box stays
| editable (the typed value is saved back to the patient with the invoice),
| so a patient with no age on file can have one entered here. Re-derive
| Senior Citizen eligibility from the typed age and recalculate every test
| row, instead of keeping the flag fixed from the stored age. New patients
| are handled by the Generate Patient ID flow, which reads the age itself.
|--------------------------------------------------------------------------
*/

let ageEligibilityTimer = null;
let ageEligibilityRequest = 0;

$(document).on('input change', '#patient_age', function () {

    if (!$('#patient_id').val() || $('#generatePatientIdBtn').is(':visible')) {
        return;
    }

    clearTimeout(ageEligibilityTimer);

    ageEligibilityTimer = setTimeout(function () {

        let requestId = ++ageEligibilityRequest;

        $.post('/diagnostic-invoice/new-patient-discount', {
            _token: $('meta[name="csrf-token"]').attr('content'),
            age: $('#patient_age').val(),
            mobile_no: $('#patient_mobile_no').val(),
            patient_name: $('#patient_name').val()
        }, function (d) {

            // A later keystroke's response supersedes this one.
            if (requestId !== ageEligibilityRequest) return;

            $('#discountMessage').text(
                d.messages && d.messages.length > 0
                    ? d.messages.join(' | ')
                    : 'Patient is not eligible for any standard discount.'
            );

            window.isEmployeeMember = d.is_member;
            window.isSeniorCitizen = parseInt($('#patient_age').val()) >= 60;

            recalculateStandardDiscountsForAllRows();
        });

    }, 400);
});

/*
|--------------------------------------------------------------------------
| PRINT
|--------------------------------------------------------------------------
*/

$(document).on(
    "click",
    ".printBtn",
    function () {
        let id =
            $(this).data('id');

        $.ajax({

            url:
                '/diagnostic-invoice/print/' +
                id,

            type:
                'GET',

            success:
                function (response) {
                    if (
                        response.status
                    ) {
                        window.open(
                            response.pdf_url,
                            '_blank'
                        );
                    }
                }
        });
    }
);
