function escapeHtml(value) {
    if (value === null || value === undefined) return '';
    return String(value)
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;');
}

function fmtMoney(value) {
    return Number(value ?? 0).toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
}

async function loadDetail() {

    let userId = document.getElementById('user_id-field').value;
    let date = document.getElementById('date-field').value;

    if (!userId || !date) {
        Swal.fire({ icon: 'warning', title: 'Select User and Date', text: 'Both fields are required to load the report.' });
        return;
    }

    const params = new URLSearchParams({ user_id: userId, date: date });

    const response = await fetch(`/cash-submission-report/list?${params.toString()}`);
    const result = await response.json();

    document.getElementById('summaryRow').style.display = 'none';
    document.getElementById('detailRow').style.display = 'none';
    document.getElementById('listCard').style.display = 'none';
    document.getElementById('noDataWrap').style.display = 'none';
    document.getElementById('printDetailBtn').style.display = 'none';

    let hasActivity = result.status && (result.ledger.length || result.transfers?.length || Number(result.summary?.non_cash_collected ?? 0) !== 0);

    if (!hasActivity) {
        document.getElementById('deficitAlert').style.display = 'none';
        document.getElementById('noDataWrap').style.display = 'block';
        return;
    }

    let s = result.summary;

    document.getElementById('summary-cash_collected').innerText = '₹' + fmtMoney(s.cash_collected);
    document.getElementById('summary-non_cash_collected').innerText = '₹' + fmtMoney(s.non_cash_collected);
    document.getElementById('summary-cash_refunded').innerText = '₹' + fmtMoney(s.cash_refunded);
    document.getElementById('summary-cash_paid_to_doctors').innerText = '₹' + fmtMoney(s.doctor_payable) + ' / ₹' + fmtMoney(s.cash_paid_to_doctors);
    // A deposit can never be negative -- a shortfall shows as 0 here, with
    // the deficit explained in the alert below.
    document.getElementById('summary-net_cash_to_deposit').innerText =
        '₹' + fmtMoney(Math.max(0, Number(s.closing_position ?? s.net_cash_to_deposit ?? 0)));

    // Deficit warning -- a negative day position means nothing to deposit.
    // It is NOT recovered from later collections; it stays pending until an
    // Admin posts an Accounts Adjustment.
    let deficitAlert = document.getElementById('deficitAlert');
    let closing = Number(s.closing_position ?? s.net_cash_to_deposit ?? 0);
    let pendingPrior = Math.abs(Number(s.pending_prior_deficit ?? 0));
    let adjustment = Number(s.adjustment_total ?? 0);
    let messages = [];

    if (closing < 0) {
        messages.push('Cash deficit of ₹' + fmtMoney(Math.abs(closing)) +
            '. Nothing to deposit; the deficit stays pending until an Admin posts an Accounts Adjustment (it is not recovered from later collections).');
    }
    if (adjustment > 0) {
        messages.push('Accounts adjustment of ₹' + fmtMoney(adjustment) + ' applied to this day.');
    }
    let transferIn = Number(s.transfer_in ?? 0);
    let transferOut = Number(s.transfer_out ?? 0);
    if (transferIn > 0) {
        messages.push('₹' + fmtMoney(transferIn) + ' received from colleagues is included in this day\'s cash.');
    }
    if (transferOut > 0) {
        messages.push('₹' + fmtMoney(transferOut) + ' given to colleagues is deducted from this day\'s cash.');
    }
    if (pendingPrior > 0) {
        messages.push('₹' + fmtMoney(pendingPrior) + ' deficit from earlier days is still unadjusted (does not reduce today\'s deposit).');
    }

    if (messages.length) {
        deficitAlert.innerText = messages.join(' ');
        deficitAlert.style.display = 'block';
    } else {
        deficitAlert.style.display = 'none';
    }
    document.getElementById('summaryRow').style.display = 'flex';
    document.getElementById('detailRow').style.display = 'flex';

    // --- Doctor payment detail table ---
    let doctorTbody = document.getElementById('doctorPaymentTableBody');
    doctorTbody.innerHTML = '';

    if (result.doctor_payments.length) {
        result.doctor_payments.forEach(row => {
            doctorTbody.innerHTML += `
            <tr>
                <td class="fw-semibold">${escapeHtml(row.invoice_no)}</td>
                <td>${escapeHtml(row.doctor_name)}</td>
                <td>${escapeHtml(row.settlement_no)}</td>
                <td>${escapeHtml(row.settlement_time)}</td>
                <td class="text-end text-danger">${fmtMoney(row.amount)}</td>
            </tr>
            `;
        });
        document.getElementById('noDoctorPaymentWrap').style.display = 'none';
    } else {
        document.getElementById('noDoctorPaymentWrap').style.display = 'block';
    }

    // --- Group-wise breakdown table ---
    let groupTbody = document.getElementById('groupBreakdownTableBody');
    groupTbody.innerHTML = '';

    result.group_breakdown.forEach(row => {
        let amountClass = row.amount >= 0 ? '' : 'text-danger';
        groupTbody.innerHTML += `
        <tr>
            <td>${escapeHtml(row.group_name)}</td>
            <td class="text-end ${amountClass}">${fmtMoney(row.amount)}</td>
        </tr>
        `;
    });

    document.getElementById('groupBreakdownTotal').innerText = '₹' + fmtMoney(s.net_cash_to_deposit);

    let tbody = document.getElementById('listTableBody');
    tbody.innerHTML = '';

    let typeBadgeClass = {
        'Collection': 'bg-success',
        'Refund': 'bg-danger',
        'Doctor Payment': 'bg-warning text-dark',
    };

    result.ledger.forEach(row => {

        let amountClass = row.amount >= 0 ? 'text-success' : 'text-danger';

        tbody.innerHTML += `
        <tr>
            <td class="fw-semibold">${escapeHtml(row.invoice_no)}</td>
            <td>${escapeHtml(row.category)}</td>
            <td>${escapeHtml(row.transaction_no)}</td>
            <td>${escapeHtml(row.transaction_to)}</td>
            <td>${escapeHtml(row.invoice_date_fmt)}</td>
            <td>${escapeHtml(row.time_fmt)}</td>
            <td class="text-end ${amountClass}">${fmtMoney(row.amount)}</td>
            <td><span class="badge ${typeBadgeClass[row.type] ?? 'bg-secondary'}">${escapeHtml(row.type)}</span></td>
            <td>${row.type === 'Collection' ? escapeHtml(row.payment_mode) : ''}</td>
            <td>${row.type === 'Collection' ? escapeHtml(row.payment_reference ?? '') : ''}</td>
        </tr>
        `;
    });

    document.getElementById('listCard').style.display = 'block';

    let printBtn = document.getElementById('printDetailBtn');
    printBtn.href = `/cash-submission-report/print?${params.toString()}`;
    printBtn.style.display = 'inline-block';
}

async function loadCategorySummary() {

    let userId = document.getElementById('user_id-field').value;
    let date = document.getElementById('date-field').value;

    if (!userId || !date) {
        Swal.fire({ icon: 'warning', title: 'Select User and Date', text: 'Both fields are required to load the summary.' });
        return;
    }

    const params = new URLSearchParams({ user_id: userId, date: date });

    document.getElementById('categorySummaryCard').style.display = 'none';
    document.getElementById('printSummaryBtn').style.display = 'none';

    const response = await fetch(`/cash-submission-report/summary?${params.toString()}`);
    const result = await response.json();

    if (!result.status) {
        Swal.fire({ icon: 'error', title: 'Error', text: 'Unable to load category wise summary.' });
        return;
    }

    let tbody = document.getElementById('categorySummaryTableBody');
    tbody.innerHTML = '';

    result.rows.forEach(row => {
        tbody.innerHTML += `
        <tr>
            <td>${escapeHtml(row.item_name)}</td>
            <td class="text-end">${fmtMoney(row.cash_collected)}</td>
            <td class="text-end">${fmtMoney(row.non_cash_collected)}</td>
            <td class="text-end fw-semibold">${fmtMoney(row.total_collected)}</td>
            <td class="text-end text-danger">${fmtMoney(row.refund)}</td>
            <td class="text-end text-danger">${fmtMoney(row.doctor_payment_cash_source)}</td>
            <td class="text-end text-danger">${fmtMoney(row.doctor_payment_non_cash_source)}</td>
            <td class="text-end fw-semibold">${fmtMoney(row.amount_to_deposit)}</td>
        </tr>
        `;
    });

    let g = result.grand_total;

    document.getElementById('catsummary-total-cash_collected').innerText = fmtMoney(g.cash_collected);
    document.getElementById('catsummary-total-non_cash_collected').innerText = fmtMoney(g.non_cash_collected);
    document.getElementById('catsummary-total-total_collected').innerText = fmtMoney(g.total_collected);
    document.getElementById('catsummary-total-refund').innerText = fmtMoney(g.refund);
    document.getElementById('catsummary-total-doctor_payment_cash_source').innerText = fmtMoney(g.doctor_payment_cash_source);
    document.getElementById('catsummary-total-doctor_payment_non_cash_source').innerText = fmtMoney(g.doctor_payment_non_cash_source);
    document.getElementById('catsummary-total-amount_to_deposit').innerText = fmtMoney(g.amount_to_deposit);

    let transferNote = document.getElementById('categoryTransferNote');
    let transfers = result.transfers;

    if (transfers && transfers.rows.length) {
        transferNote.innerText = 'Cash transfers with colleagues: received ₹' + fmtMoney(transfers.in) +
            ', given ₹' + fmtMoney(transfers.out) + '. Amount to deposit after transfers: ₹' +
            fmtMoney(Math.max(0, Number(g.amount_to_deposit) + transfers.in - transfers.out)) + '.';
        transferNote.style.display = 'block';
    } else {
        transferNote.style.display = 'none';
    }

    let handover = result.handover;
    let handoverRow = (label, r, cls) => `
        <tr class="${cls}">
            <td>${escapeHtml(label)}</td>
            <td class="text-end">${fmtMoney(r.position)}</td>
            <td class="text-end">${fmtMoney(r.transfer)}</td>
            <td class="text-end">${fmtMoney(r.cover)}</td>
            <td class="text-end fw-semibold">${fmtMoney(r.handover)}</td>
        </tr>`;

    if (handover) {
        document.getElementById('categoryHandoverBody').innerHTML =
            handover.rows.map(r => handoverRow(r.item_name, r, '')).join('') +
            handoverRow('Total', handover.totals, 'table-light fw-bold');
    }

    document.getElementById('categoryHandover').style.display = handover ? 'block' : 'none';

    document.getElementById('categorySummaryCard').style.display = 'block';

    let printBtn = document.getElementById('printSummaryBtn');
    printBtn.href = `/cash-submission-report/print-summary?${params.toString()}`;
    printBtn.style.display = 'inline-block';
}

// Selecting a tab both loads its report and controls which Print button
// shows -- only the active tab's Print button is ever visible. Bound to
// plain click (not shown.bs.tab) so re-clicking the already-active tab
// still reloads for a changed user/date, which shown.bs.tab wouldn't fire
// for since Bootstrap only raises it on an actual tab switch.
document.getElementById('detailTabLink').addEventListener('click', function () {
    document.getElementById('printSummaryBtn').style.display = 'none';
    loadDetail();
});

document.getElementById('summaryTabLink').addEventListener('click', function () {
    document.getElementById('printDetailBtn').style.display = 'none';
    loadCategorySummary();
});

document.getElementById('date-field').value = new Date().toISOString().substring(0, 10);
