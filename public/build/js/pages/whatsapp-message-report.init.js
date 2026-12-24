function escapeHtml(value) {
    if (value === null || value === undefined) return '';
    return String(value)
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;');
}

function successRate(sent, failed) {
    // Based on attempted sends only -- an admin-skipped send was never
    // attempted, so it shouldn't drag the percentage down.
    let attempted = sent + failed;
    if (!attempted) return '0%';
    return Math.round((sent / attempted) * 100) + '%';
}

// A category cell's headline number is always its SENT count -- so summing
// every category cell in a row equals that row's own Sent column, the same
// way summing Sent+Failed+Skipped equals Total. Anything that didn't go out
// (Failed/Skipped) is named in small text underneath instead of being
// folded silently into the headline number.
function renderTypeCell(stats) {
    stats = stats || { sent: 0, failed: 0, skipped: 0 };
    let notes = [];
    if (stats.failed) notes.push(`<span class="text-danger">${stats.failed} failed</span>`);
    if (stats.skipped) notes.push(`<span class="text-secondary">${stats.skipped} skipped</span>`);
    let noteHtml = notes.length ? `<div class="small">${notes.join(', ')}</div>` : '';
    // Labelling "sent" inline (not relying on the column header alone) so
    // the number is self-explanatory without reading the legend above.
    let sentHtml = stats.sent
        ? `<div class="fw-semibold text-success">${stats.sent} <span class="small fw-normal text-muted">sent</span></div>`
        : `<div class="text-muted">0</div>`;
    return `<td class="text-end">${sentHtml}${noteHtml}</td>`;
}

// Clicking the count opens that day's session list (number, times, outcome).
function renderChatbotCell(stats, date) {
    stats = stats || { sessions: 0, numbers: 0, booked: 0 };
    if (!stats.sessions) return '<td class="text-end"><div class="text-muted">0</div></td>';

    let count = date
        ? `<a href="javascript:void(0)" class="fw-semibold text-decoration-underline view-chat-btn" data-date="${date}">${stats.sessions}</a>`
        : `<span class="fw-semibold">${stats.sessions}</span>`;
    let booked = stats.booked ? `<div class="small text-success">${stats.booked} booked</div>` : '';

    return `<td class="text-end">${count}${booked}</td>`;
}

function renderChatSessions(sessions) {
    let badge = {
        'Booked': 'bg-success',
        'Handed to Staff': 'bg-warning text-dark',
        'In Progress': 'bg-info',
    };

    document.getElementById('chatSessionCard').style.display = sessions.length ? 'block' : 'none';
    document.getElementById('chatSessionCount').innerText = sessions.length;
    document.getElementById('chatSessionTableBody').innerHTML = sessions.map(s => `
        <tr>
            <td data-label="Started">${escapeHtml(s.start_time)}</td>
            <td data-label="Last Message">${escapeHtml(s.last_time)}</td>
            <td data-label="Mobile No" class="fw-semibold">${escapeHtml(s.mobile)}</td>
            <td data-label="WhatsApp Name">${escapeHtml(s.name) || '-'}</td>
            <td data-label="Messages Received" class="text-end">${s.messages_in}</td>
            <td data-label="Bot Replies" class="text-end">${s.replies}</td>
            <td data-label="Outcome"><span class="badge ${badge[s.status] ?? 'bg-secondary'}">${escapeHtml(s.status)}</span></td>
            <td data-label="Appointment">${escapeHtml(s.appointments) || '-'}</td>
        </tr>`).join('');
}

// Delivery receipts are a breakdown of Sent (see the "How to read" note):
// awaiting = sent messages with no delivered/read/failed receipt yet.
function renderDeliveryCards(prefix, totals) {
    let delivered = totals.delivered_count || 0;
    let notDelivered = totals.not_delivered_count || 0;
    document.getElementById(`${prefix}-delivered_count`).innerText = delivered;
    document.getElementById(`${prefix}-read_count`).innerText = totals.read_count || 0;
    document.getElementById(`${prefix}-not_delivered_count`).innerText = notDelivered;
    document.getElementById(`${prefix}-awaiting_count`).innerText =
        Math.max(0, (totals.sent_count || 0) - delivered - notDelivered);
}

function renderDeliveryCell(row) {
    if (row.status !== 'SENT') return '<span class="text-muted">-</span>';

    let badgeClass = {
        'READ': 'bg-primary',
        'DELIVERED': 'bg-success',
        'FAILED': 'bg-danger',
        'SENT': 'bg-info',
    }[row.delivery_status] ?? 'bg-warning text-dark';

    let lines = [];
    if (row.read_at_fmt) lines.push(`Read ${escapeHtml(row.read_at_fmt)}`);
    if (row.delivered_at_fmt) lines.push(`Delivered ${escapeHtml(row.delivered_at_fmt)}`);
    if (row.delivery_status === 'FAILED') {
        if (row.delivery_failed_at_fmt) lines.push(`Failed ${escapeHtml(row.delivery_failed_at_fmt)}`);
        if (row.delivery_failure_reason) lines.push(`<span class="text-danger">${escapeHtml(row.delivery_failure_reason)}</span>`);
    }

    let detail = lines.length ? `<div class="small text-muted mt-1">${lines.join('<br>')}</div>` : '';
    return `<span class="badge ${badgeClass}">${escapeHtml(row.delivery_label)}</span>${detail}`;
}

/* ==========================================================
   SUMMARY TAB
========================================================== */

let summaryRequestSeq = 0;

async function loadSummary() {

    let fromDate = document.getElementById('summary_from_date-field').value;
    let toDate = document.getElementById('summary_to_date-field').value;

    if (!fromDate || !toDate) {
        Swal.fire({ icon: 'warning', title: 'Missing Dates', text: 'Please select both From Date and To Date.' });
        return;
    }

    const mySeq = ++summaryRequestSeq;

    const params = new URLSearchParams({ from_date: fromDate, to_date: toDate });

    const response = await fetch(`/whatsapp-message-report/summary?${params.toString()}`);
    const result = await response.json();

    if (mySeq !== summaryRequestSeq) return;

    document.getElementById('summaryTotalsRow').style.display = 'none';
    document.getElementById('summaryDeliveryRow').style.display = 'none';
    document.getElementById('summaryCard').style.display = 'none';
    document.getElementById('summaryNoDataWrap').style.display = 'none';
    document.getElementById('printSummaryBtn').style.display = 'none';

    if (!result.status || !result.rows.length) {
        document.getElementById('summaryNoDataWrap').style.display = 'block';
        return;
    }

    let g = result.grand_total;

    document.getElementById('grand-total_count').innerText = g.total_count;
    document.getElementById('grand-sent_count').innerText = g.sent_count;
    document.getElementById('grand-failed_count').innerText = g.failed_count;
    document.getElementById('grand-skipped_count').innerText = g.skipped_count;
    document.getElementById('grand-success_rate').innerText = successRate(g.sent_count, g.failed_count);

    renderDeliveryCards('grand', g);

    document.getElementById('summaryTotalsRow').style.display = 'flex';
    document.getElementById('summaryDeliveryRow').style.display = 'flex';

    // Category columns are whatever distinct message types actually exist in
    // whatsapp_message_logs -- rebuild the header every load so a brand-new
    // category shows up automatically, no markup change needed.
    const typeColumns = result.type_columns || [];
    const headRow = document.getElementById('summaryTableHeadRow');
    headRow.querySelectorAll('.dynamic-type-col').forEach(th => th.remove());
    const actionTh = headRow.lastElementChild;
    typeColumns.forEach(col => {
        let th = document.createElement('th');
        th.className = 'text-end dynamic-type-col';
        th.textContent = col.label;
        headRow.insertBefore(th, actionTh);
    });
    let chatTh = document.createElement('th');
    chatTh.className = 'text-end dynamic-type-col';
    chatTh.textContent = 'Chatbot Sessions';
    headRow.insertBefore(chatTh, actionTh);

    let tbody = document.getElementById('summaryTableBody');
    tbody.innerHTML = '';

    result.rows.forEach(row => {
        let typeCells = typeColumns.map(col => renderTypeCell(row.types[col.key])).join('');
        tbody.innerHTML += `
        <tr>
            <td class="fw-semibold">${escapeHtml(row.date_fmt)}</td>
            <td class="text-end">${row.total_count}</td>
            <td class="text-end text-success">${row.sent_count}</td>
            <td class="text-end ${row.failed_count > 0 ? 'text-danger fw-semibold' : ''}">${row.failed_count}</td>
            <td class="text-end">${row.skipped_count}</td>
            <td class="text-end text-success">${row.delivered_count}</td>
            <td class="text-end text-primary">${row.read_count}</td>
            <td class="text-end ${row.not_delivered_count > 0 ? 'text-danger fw-semibold' : ''}">${row.not_delivered_count}</td>
            ${typeCells}
            ${renderChatbotCell(row.chatbot, row.log_date)}
            <td class="text-center">
                <button type="button" class="btn btn-sm btn-soft-primary view-day-btn" data-date="${row.log_date}">
                    <i class="ri-eye-line"></i> View
                </button>
            </td>
        </tr>
        `;
    });

    let totalTypeCells = typeColumns.map(col => renderTypeCell(g.types[col.key])).join('');
    tbody.innerHTML += `
    <tr class="table-light fw-bold">
        <td>Total</td>
        <td class="text-end">${g.total_count}</td>
        <td class="text-end">${g.sent_count}</td>
        <td class="text-end">${g.failed_count}</td>
        <td class="text-end">${g.skipped_count}</td>
        <td class="text-end">${g.delivered_count}</td>
        <td class="text-end">${g.read_count}</td>
        <td class="text-end">${g.not_delivered_count}</td>
        ${totalTypeCells}
        ${renderChatbotCell(g.chatbot)}
        <td></td>
    </tr>
    `;

    document.getElementById('summaryCard').style.display = 'block';

    let printBtn = document.getElementById('printSummaryBtn');
    printBtn.href = `/whatsapp-message-report/print-summary?${params.toString()}`;
    printBtn.style.display = 'inline-block';
}

document.getElementById('loadSummaryBtn').addEventListener('click', loadSummary);

document.getElementById('summaryTableBody').addEventListener('click', async function (e) {

    let btn = e.target.closest('.view-day-btn, .view-chat-btn');
    if (!btn) return;

    // Jump to the Detail tab and load that specific day.
    document.querySelector('a[href="#detailTab"]').click();
    setFlatpickrValue('detail_date-field', btn.dataset.date);
    await loadDetail();

    if (btn.classList.contains('view-chat-btn')) {
        document.getElementById('chatSessionCard').scrollIntoView({ behavior: 'smooth', block: 'start' });
    }
});

/* ==========================================================
   DETAIL TAB
========================================================== */

let typeBadgeClass = {
    'Invoice': 'bg-primary',
    'Test Report': 'bg-info text-dark',
    'Appointment': 'bg-success',
    'OTP (Legacy)': 'bg-secondary',
    'Appointment Booking OTP': 'bg-secondary',
    'Password Reset OTP': 'bg-dark',
    'Appointment Reassigned (Blackout)': 'bg-warning text-dark',
    'Doctor Schedule Change': 'bg-warning text-dark',
    'Non-Pathology Report': 'bg-info text-dark',
    'USG Report': 'bg-info text-dark',
};

/* Resend (failed / not-delivered rows only; the server decides eligibility) */
function renderResendCell(row) {
    if (row.can_resend) {
        return `<button type="button" class="btn btn-sm btn-outline-primary resend-btn" data-id="${row.id}" data-mobile="${escapeHtml(row.mobile_no)}" data-ref="${escapeHtml(row.invoice_no)}" data-type="${escapeHtml(row.type_label)}"><i class="ri-send-plane-line align-middle"></i> Resend</button>`;
    }
    if (row.resent_info) {
        return `<span class="small text-success">${escapeHtml(row.resent_info)}</span>`;
    }
    if (row.resend_note) {
        return `<span class="small text-muted">${escapeHtml(row.resend_note)}</span>`;
    }
    return '-';
}

document.getElementById('detailTableBody').addEventListener('click', async function (e) {
    const btn = e.target.closest('.resend-btn');
    if (!btn) return;

    const confirm = await Swal.fire({
        title: 'Resend this WhatsApp message?',
        html: `${escapeHtml(btn.dataset.type)} for <b>${escapeHtml(btn.dataset.ref)}</b><br>will be sent again to <b>${escapeHtml(btn.dataset.mobile)}</b>.`,
        icon: 'question',
        showCancelButton: true,
        confirmButtonText: 'Resend',
    });
    if (!confirm.isConfirmed) return;

    btn.disabled = true;

    let result;
    try {
        const response = await fetch(`/whatsapp-message-report/resend/${btn.dataset.id}`, {
            method: 'POST',
            headers: {
                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                'Accept': 'application/json',
            },
        });
        result = await response.json();
    } catch (err) {
        result = { status: false, message: 'Could not reach the server. Please try again.' };
    }

    await Swal.fire({
        icon: result.status ? 'success' : 'error',
        title: result.status ? 'Done' : 'Not sent',
        text: result.message || '',
    });

    // Reload the day so the row shows its new state (and any new log row).
    loadDetail();
});

let detailRequestSeq = 0;

async function loadDetail() {

    let date = document.getElementById('detail_date-field').value;

    if (!date) {
        Swal.fire({ icon: 'warning', title: 'Missing Date', text: 'Please select a date.' });
        return;
    }

    const mySeq = ++detailRequestSeq;

    const params = new URLSearchParams({ date: date });

    const response = await fetch(`/whatsapp-message-report/detail?${params.toString()}`);
    const result = await response.json();

    if (mySeq !== detailRequestSeq) return;

    document.getElementById('detailTotalsRow').style.display = 'none';
    document.getElementById('detailDeliveryRow').style.display = 'none';
    document.getElementById('detailCard').style.display = 'none';
    document.getElementById('detailNoDataWrap').style.display = 'none';
    document.getElementById('printDetailBtn').style.display = 'none';

    let chatSessions = (result.status && result.chat_sessions) || [];
    renderChatSessions(chatSessions);

    let printBtn = document.getElementById('printDetailBtn');
    printBtn.href = `/whatsapp-message-report/print-detail?${params.toString()}`;

    if (!result.status || (!result.rows.length && !chatSessions.length)) {
        document.getElementById('detailNoDataWrap').style.display = 'block';
        return;
    }

    let s = result.summary;

    document.getElementById('detail-total_count').innerText = s.total_count;
    document.getElementById('detail-sent_count').innerText = s.sent_count;
    document.getElementById('detail-failed_count').innerText = s.failed_count;
    document.getElementById('detail-skipped_count').innerText = s.skipped_count;
    document.getElementById('detail-success_rate').innerText = successRate(s.sent_count, s.failed_count);

    renderDeliveryCards('detail', s);

    document.getElementById('detailTotalsRow').style.display = 'flex';
    document.getElementById('detailDeliveryRow').style.display = 'flex';

    let statusBadgeClass = {
        'SENT': 'bg-success',
        'FAILED': 'bg-danger',
        'SKIPPED': 'bg-secondary',
    };

    let tbody = document.getElementById('detailTableBody');
    tbody.innerHTML = '';

    result.rows.forEach(row => {
        tbody.innerHTML += `
        <tr>
            <td data-label="Time">${escapeHtml(row.time_fmt)}</td>
            <td data-label="Invoice / Appt No" class="fw-semibold">${escapeHtml(row.invoice_no)}</td>
            <td data-label="Patient / User">${escapeHtml(row.patient_name) || '-'}</td>
            <td data-label="Mobile No">${escapeHtml(row.mobile_no)}</td>
            <td data-label="Type"><span class="badge ${typeBadgeClass[row.type_label] ?? 'bg-secondary'}">${escapeHtml(row.type_label)}</span></td>
            <td data-label="Status"><span class="badge ${statusBadgeClass[row.status] ?? 'bg-secondary'}">${escapeHtml(row.status)}</span></td>
            <td data-label="Delivery">${renderDeliveryCell(row)}</td>
            <td data-label="Message ID / Error" class="small" title="${escapeHtml(row.response_preview ?? '')}">${row.status === 'SENT' ? escapeHtml(row.message_id) || '-' : escapeHtml(row.response_preview) || '-'}</td>
            <td data-label="Action">${renderResendCell(row)}</td>
        </tr>
        `;
    });

    document.getElementById('detailCard').style.display = result.rows.length ? 'block' : 'none';

    printBtn.style.display = 'inline-block';
}

document.getElementById('loadDetailBtn').addEventListener('click', loadDetail);

/* ==========================================================
   HELD & RELEASED TAB (day-wise -> item-wise, same shape as
   Summary -> Detail above, but entirely separate data/UI since
   it's an admin-only due-payment-hold bookkeeping trail, not a
   real send count)
========================================================== */

let heldSummaryRequestSeq = 0;

async function loadHeldSummary() {

    let fromDate = document.getElementById('held_from_date-field').value;
    let toDate = document.getElementById('held_to_date-field').value;

    if (!fromDate || !toDate) {
        Swal.fire({ icon: 'warning', title: 'Missing Dates', text: 'Please select both From Date and To Date.' });
        return;
    }

    const mySeq = ++heldSummaryRequestSeq;

    const params = new URLSearchParams({ from_date: fromDate, to_date: toDate });

    const response = await fetch(`/whatsapp-message-report/held-summary?${params.toString()}`);
    const result = await response.json();

    if (mySeq !== heldSummaryRequestSeq) return;

    document.getElementById('heldSummaryTotalsRow').style.display = 'none';
    document.getElementById('heldSummaryCard').style.display = 'none';
    document.getElementById('heldSummaryNoDataWrap').style.display = 'none';
    document.getElementById('heldDetailCard').style.display = 'none';

    if (!result.status || !result.rows.length) {
        document.getElementById('heldSummaryNoDataWrap').style.display = 'block';
        return;
    }

    let g = result.grand_total;

    document.getElementById('held-held_count').innerText = g.held_count;
    document.getElementById('held-released_count').innerText = g.released_count;

    document.getElementById('heldSummaryTotalsRow').style.display = 'flex';

    let tbody = document.getElementById('heldSummaryTableBody');
    tbody.innerHTML = '';

    result.rows.forEach(row => {
        tbody.innerHTML += `
        <tr>
            <td class="fw-semibold">${escapeHtml(row.date_fmt)}</td>
            <td class="text-end">${row.held_count}</td>
            <td class="text-end">${row.released_count}</td>
            <td class="text-center">
                <button type="button" class="btn btn-sm btn-soft-primary view-held-day-btn" data-date="${row.log_date}">
                    <i class="ri-eye-line"></i> View
                </button>
            </td>
        </tr>
        `;
    });

    tbody.innerHTML += `
    <tr class="table-light fw-bold">
        <td>Total</td>
        <td class="text-end">${g.held_count}</td>
        <td class="text-end">${g.released_count}</td>
        <td></td>
    </tr>
    `;

    document.getElementById('heldSummaryCard').style.display = 'block';
}

document.getElementById('loadHeldSummaryBtn').addEventListener('click', loadHeldSummary);

document.getElementById('heldSummaryTableBody').addEventListener('click', function (e) {

    let btn = e.target.closest('.view-held-day-btn');
    if (!btn) return;

    loadHeldDetail(btn.dataset.date);
});

let heldStatusLabel = { 'HELD_DUE': 'Held (Pending)', 'RELEASED': 'Released' };
let heldStatusBadgeClass = { 'HELD_DUE': 'bg-warning', 'RELEASED': 'bg-info' };

async function loadHeldDetail(date) {

    const params = new URLSearchParams({ date: date });

    const response = await fetch(`/whatsapp-message-report/held-detail?${params.toString()}`);
    const result = await response.json();

    document.getElementById('heldDetailCard').style.display = 'none';

    if (!result.status || !result.rows.length) return;

    document.getElementById('heldDetailCardTitle').innerText = `Held / Released Detail -- ${date}`;

    let tbody = document.getElementById('heldDetailTableBody');
    tbody.innerHTML = '';

    result.rows.forEach(row => {
        tbody.innerHTML += `
        <tr>
            <td class="fw-semibold">${escapeHtml(row.invoice_no)}</td>
            <td>${escapeHtml(row.patient_name) || '-'}</td>
            <td>${escapeHtml(row.mobile_no)}</td>
            <td>${escapeHtml(row.type_label)}</td>
            <td><span class="badge ${heldStatusBadgeClass[row.status] ?? 'bg-secondary'}">${heldStatusLabel[row.status] ?? escapeHtml(row.status)}</span></td>
            <td>${escapeHtml(row.held_at_fmt)}</td>
            <td>${row.released_at_fmt ? escapeHtml(row.released_at_fmt) : '-'}</td>
            <td class="text-end">${Number(row.due_amount_now).toFixed(2)}</td>
        </tr>
        `;
    });

    document.getElementById('heldDetailCard').style.display = 'block';
    document.getElementById('heldDetailCard').scrollIntoView({ behavior: 'smooth', block: 'nearest' });
}

/* ==========================================================
   INIT (default: last 7 days for summary, today for detail)
========================================================== */

document.getElementById('summary_to_date-field').value = new Date().toISOString().substring(0, 10);
document.getElementById('summary_from_date-field').value = new Date(Date.now() - 6 * 24 * 60 * 60 * 1000).toISOString().substring(0, 10);
document.getElementById('detail_date-field').value = new Date().toISOString().substring(0, 10);
document.getElementById('held_to_date-field').value = new Date().toISOString().substring(0, 10);
document.getElementById('held_from_date-field').value = new Date(Date.now() - 6 * 24 * 60 * 60 * 1000).toISOString().substring(0, 10);
