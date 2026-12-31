(function () {

    const money = v => '₹' + Number(v ?? 0).toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 });

    const esc = v => String(v ?? '')
        .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');

    const badges = {
        REQUESTED: 'bg-warning text-dark',
        ACCEPTED: 'bg-success',
        REJECTED: 'bg-danger',
        CANCELLED: 'bg-secondary',
        EXPIRED: 'bg-secondary'
    };

    const button = (id, action, label, style) =>
        `<button type="button" class="btn btn-sm ${style} me-1" data-id="${id}" data-action="${action}">${label}</button>`;

    async function post(url, body) {
        const response = await fetch(url, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                'Accept': 'application/json'
            },
            body: JSON.stringify(body ?? {})
        });

        const result = await response.json();

        if (!result.status) {
            const text = result.errors ? Object.values(result.errors).flat().join(', ') : result.message;
            await Swal.fire({ icon: 'error', title: 'Not done', text: text ?? 'Please try again.' });
        } else {
            await Swal.fire({ icon: 'success', title: result.message, timer: 1500, showConfirmButton: false });
        }

        await load();

        return result.status;
    }

    // The all-employees table is only on the page for an Admin.
    const historyCard = document.getElementById('historyCard');
    let historyPage = 1;
    let historyRequest = 0;

    async function loadHistory() {
        if (!historyCard) return;

        const params = new URLSearchParams({
            page: historyPage,
            from_date: document.getElementById('historyFrom').value,
            to_date: document.getElementById('historyTo').value,
            user_id: document.getElementById('historyUser').value,
            status: document.getElementById('historyStatus').value
        });

        const current = ++historyRequest;
        const response = await fetch('/cash-transfer/history?' + params, { headers: { 'Accept': 'application/json' } });
        const result = await response.json().catch(() => ({ status: false }));

        // A slower, older filter must not overwrite a newer one.
        if (current !== historyRequest) return;

        const body = document.getElementById('historyBody');

        if (!response.ok || !result.status) {
            body.innerHTML = '<tr><td colspan="8" class="text-center text-danger">Could not load the transfers. Please refresh the page.</td></tr>';
            return;
        }

        body.innerHTML = result.transfers.map(t => `<tr>
                <td>${esc(t.transfer_no)}${t.is_return ? '<br><small class="text-muted">Return</small>' : ''}</td>
                <td>${esc(t.date)}</td>
                <td>${esc(t.from_name)}</td>
                <td>${esc(t.to_name)}</td>
                <td class="text-end">${money(t.amount)}</td>
                <td><span class="badge ${badges[t.status] ?? 'bg-secondary'}">${esc(t.status)}</span></td>
                <td>${esc(t.responded_at ?? '-')}</td>
                <td>${esc(t.note ?? '')}</td>
            </tr>`).join('') || '<tr><td colspan="8" class="text-center text-muted">No transfers found.</td></tr>';

        historyPage = result.current_page;
        document.getElementById('historyInfo').innerText = `Page ${result.current_page} of ${result.last_page} (${result.total} transfers)`;
        document.getElementById('historyPrev').disabled = result.current_page <= 1;
        document.getElementById('historyNext').disabled = result.current_page >= result.last_page;
    }

    if (historyCard) {
        const filters = ['historyFrom', 'historyTo', 'historyUser', 'historyStatus'].map(id => document.getElementById(id));

        filters.forEach(el => el.addEventListener('change', () => {
            historyPage = 1;
            loadHistory();
        }));

        document.getElementById('historyReset').addEventListener('click', () => {
            filters.forEach(el => el.value = '');
            historyPage = 1;
            loadHistory();
        });

        document.getElementById('historyPrev').addEventListener('click', () => {
            historyPage--;
            loadHistory();
        });

        document.getElementById('historyNext').addEventListener('click', () => {
            historyPage++;
            loadHistory();
        });
    }

    async function load() {
        loadHistory();

        const placeholder = document.getElementById('fromUser');
        if (!placeholder.options.length) placeholder.innerHTML = '<option value="">Loading...</option>';

        const response = await fetch('/cash-transfer/data', { headers: { 'Accept': 'application/json' } });
        const result = await response.json().catch(() => ({ status: false }));

        if (!response.ok || !result.status) {
            Swal.fire({ icon: 'error', title: 'Could not load Cash Transfer', text: 'Please refresh the page. If it happens again, tell the Admin.' });
            return;
        }

        document.getElementById('myCash').innerText = money(result.cash_in_hand);
        document.getElementById('myAvailable').innerText = money(result.available);
        document.getElementById('myDoctorDue').innerText = money(result.doctor_due);

        const short = Math.round((result.doctor_due - result.cash_in_hand) * 100) / 100;
        document.getElementById('myShort').innerText = money(short);
        document.getElementById('myShortWrap').style.display = short > 0 ? '' : 'none';

        const select = document.getElementById('fromUser');
        const selected = select.value;

        // Only the exact shortfall can be borrowed.
        const need = Number(result.shortfall);
        document.getElementById('amount').value = need > 0 ? need.toFixed(2) : '';
        document.getElementById('requestBtn').disabled = need <= 0;

        select.innerHTML = '<option value="">Select...</option>' + result.colleagues
            .sort((a, b) => b.available - a.available)
            .map(c => `<option value="${c.id}" ${c.available < need || c.available <= 0 ? 'disabled' : ''}>${esc(c.name)} — can give ${money(c.available)}</option>`)
            .join('');
        select.value = selected;

        document.getElementById('transferBody').innerHTML = result.transfers.map(t => {
            const open = t.status === 'REQUESTED';
            let actions = '';

            if (open && t.giving) {
                actions = button(t.id, 'accept', 'Accept', 'btn-success') + button(t.id, 'reject', 'Decline', 'btn-light');
            } else if (open) {
                actions = button(t.id, 'cancel', 'Cancel', 'btn-light');
            } else if (t.status === 'ACCEPTED' && t.giving && t.is_today && !t.is_return) {
                actions = button(t.id, 'return', 'Ask for it back', 'btn-light');
            }

            const who = t.giving
                ? (open ? `<b>${esc(t.other_name)}</b> asks you for cash` : `You gave to <b>${esc(t.other_name)}</b>`)
                : (open ? `You asked <b>${esc(t.other_name)}</b>` : `From <b>${esc(t.other_name)}</b>`);

            return `<tr>
                <td>${esc(t.transfer_no)}</td>
                <td>${esc(t.date)}</td>
                <td>${who}${t.note ? `<br><small class="text-muted">${esc(t.note)}</small>` : ''}</td>
                <td class="text-end">${money(t.amount)}</td>
                <td><span class="badge ${badges[t.status] ?? 'bg-secondary'}">${esc(t.status)}</span></td>
                <td class="text-nowrap">${actions}</td>
            </tr>`;
        }).join('') || '<tr><td colspan="6" class="text-center text-muted">No transfers yet.</td></tr>';
    }

    document.getElementById('requestBtn').addEventListener('click', async function () {
        const fromUser = document.getElementById('fromUser').value;
        const amount = document.getElementById('amount').value;

        if (!fromUser || !(Number(amount) > 0)) {
            Swal.fire({ icon: 'warning', title: 'Select a colleague' });
            return;
        }

        this.disabled = true;

        const sent = await post('/cash-transfer/store', {
            from_user_id: fromUser,
            amount: amount,
            note: document.getElementById('note').value
        });

        if (sent) {
            document.getElementById('note').value = '';
        }

        // load() (run by post) has already set the button for the new figures.
        this.disabled = !(Number(document.getElementById('amount').value) > 0);
    });

    document.getElementById('transferBody').addEventListener('click', async function (e) {
        const btn = e.target.closest('button[data-action]');

        if (!btn) return;

        if (btn.dataset.action === 'accept') {
            const answer = await Swal.fire({
                icon: 'question',
                title: 'Have you handed over the cash?',
                showCancelButton: true,
                confirmButtonText: 'Yes, accept'
            });

            if (!answer.isConfirmed) return;
        }

        btn.disabled = true;
        await post(`/cash-transfer/${btn.dataset.id}/${btn.dataset.action}`);
    });

    document.getElementById('refreshBtn').addEventListener('click', load);

    load();
})();
