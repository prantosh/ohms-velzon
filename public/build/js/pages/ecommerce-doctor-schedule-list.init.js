let scheduleDataTable = null;

const SCHEDULE_DAYS = ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'];

function escapeAttr(value) {
    if (value === null || value === undefined) return '';
    return String(value)
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;');
}

/*
|--------------------------------------------------------------------------
| LOAD SCHEDULES
|--------------------------------------------------------------------------
*/

function loadSchedules() {

    $.ajax({

        url: "/doctor-schedules/list",

        type: "GET",

        success: function (response) {

            let tbody =
                $("#scheduleTableBody");


            if ($.fn.DataTable.isDataTable('#scheduleTable')) {

                $('#scheduleTable')
                    .DataTable()
                    .clear()
                    .destroy();
            }

            tbody.html('');

            response.data.forEach(function (raw) {

                let sessions = raw.sessions || [];

                tbody.append(`

                    <tr>

                        <td>${raw.id}</td>

                        <td>

                            ${raw.doctor && raw.doctor.doctor_image ? `<img src="/uploads/doctors/${raw.doctor.doctor_image}" class="rounded-circle avatar-sm" style="object-fit:cover; width:40px; height:40px;">`
                             :
                             `<div class="avatar-sm rounded-circle bg-light d-flex align-items-center justify-content-center">
                              <i class="ri-user-3-line fs-5 text-muted"></i>
                              </div>`
                            }

                        </td>
                        <td>
                            ${raw.doctor
                        ? raw.doctor.doctor_name
                        : ''}
                        </td>
                        <td>
                        ${raw.doctor && raw.doctor.specialisation_display
                        ? raw.doctor.specialisation_display
                        : ''}
                        </td>
                        ${SCHEDULE_DAYS.map(day => `<td>${formatDaySessions(sessions, day)}</td>`).join('')}

                        <td>${raw.status == 1 ? 'Active' : 'Inactive'}</td>

                        <td>

                            <div class="d-flex gap-2">

                                <button class="btn btn-sm btn-soft-info editBtn"

                                        data-id="${raw.id}"

                                        data-doctor_id="${raw.doctor_id}"

                                        data-status="${raw.status}"

                                        data-sessions="${escapeAttr(JSON.stringify(sessions))}">

                                    <i class="ri-pencil-fill"></i>

                                </button>

                                <button class="btn btn-sm btn-soft-warning unavailableDatesBtn"
                                        title="Mark specific calendar dates unavailable"
                                        data-doctor_id="${raw.doctor_id}"
                                        data-doctor_name="${raw.doctor ? escapeAttr(raw.doctor.doctor_name) : ''}">

                                    <i class="ri-calendar-close-fill"></i>

                                </button>

                                <button class="btn btn-sm btn-soft-danger deleteBtn"
                                        data-id="${raw.id}">

                                    <i class="ri-delete-bin-5-fill"></i>

                                </button>

                            </div>


                        </td>

                    </tr>
                `);
            });

            scheduleDataTable =
                $('#scheduleTable').DataTable({

                    responsive: true,

                    paging: true,

                    searching: true,

                    ordering: false,

                    destroy: true,

                    lengthChange: false,

                    info: true,
                    dom: 'rtip'
                });


        },

        error: function (xhr) {

            console.log(xhr.responseText);
        }
    });
}

function formatDaySessions(sessions, day) {

    let daySessions = sessions.filter(s => s.day_of_week === day);

    if (!daySessions.length) {
        return '<span class="text-muted">OFF</span>';
    }

    return daySessions.map(function (s) {
        let range = s.is_by_appointment
            ? 'By Appointment'
            : s.start_time.substring(0, 5) + '-' + s.end_time.substring(0, 5);
        return s.session_label ? `${range} (${escapeAttr(s.session_label)})` : range;
    }).join('<br>');
}

/*
|--------------------------------------------------------------------------
| SESSION ROW TEMPLATE (add/edit modal)
|--------------------------------------------------------------------------
*/

function sessionRowTemplate(day, session) {

    session = session || {};

    let id = session.id || '';
    let label = session.session_label || '';
    let start = session.start_time ? session.start_time.substring(0, 5) : '';
    let end = session.end_time ? session.end_time.substring(0, 5) : '';
    let maxPatient = session.max_patient || '';
    let byAppointment = !!session.is_by_appointment;

    // "By Appointment" only controls how this session is DISPLAYED (staff
    // calendar, public schedule PDF) and whether the public patient booking
    // page offers it -- the real time is always required and is always used
    // for internal staff booking, so the time inputs stay visible/required
    // regardless of this checkbox.
    return `
    <div class="session-row border rounded p-2 mb-2 bg-light-subtle" data-day="${day}">
        <input type="hidden" class="session-id-field" value="${id}">
        <div class="row g-2">
            <div class="col-12">
                <input type="text" class="form-control form-control-sm session-label-field"
                       placeholder="Label (optional, e.g. Morning)" value="${escapeAttr(label)}">
            </div>
            <div class="col-12">
                <div class="form-check">
                    <input type="checkbox" class="form-check-input session-by-appointment-field"
                           ${byAppointment ? 'checked' : ''}>
                    <label class="form-check-label small">
                        By Appointment (show as "By Appointment" on the calendar/public schedule
                        instead of this time; not offered on the public online booking page)
                    </label>
                </div>
            </div>
            <div class="col-6">
                <input type="time" class="form-control form-control-sm session-start-field" value="${start}" required>
            </div>
            <div class="col-6">
                <input type="time" class="form-control form-control-sm session-end-field" value="${end}" required>
            </div>
            <div class="col-8">
                <input type="number" min="1" class="form-control form-control-sm session-max-patient-field"
                       placeholder="Max Patient" value="${maxPatient}" required>
            </div>
            <div class="col-4">
                <button type="button" class="btn btn-sm btn-outline-danger w-100 remove-session-btn" title="Remove">
                    <i class="ri-delete-bin-line"></i>
                </button>
            </div>
        </div>
    </div>
    `;
}

function refreshNoSessionsLabel(day) {

    let container = $('#sessions-' + day);
    let label = $('.no-sessions-label[data-day="' + day + '"]');

    label.toggle(container.children('.session-row').length === 0);
}

function addSessionRow(day, session) {

    $('#sessions-' + day).append(sessionRowTemplate(day, session));
    refreshNoSessionsLabel(day);
}

$(document).on('click', '.add-session-btn', function () {

    addSessionRow($(this).data('day'), null);
});

$(document).on('click', '.remove-session-btn', function () {

    let row = $(this).closest('.session-row');
    let day = row.data('day');

    row.remove();
    refreshNoSessionsLabel(day);
});

/*
|--------------------------------------------------------------------------
| EDIT
|--------------------------------------------------------------------------
*/

$(document).on(
    "click",
    ".editBtn",
    function () {

        $("#id-field")
            .val($(this).data("id"));

        $("#doctor_id-field")
            .val($(this).data("doctor_id"));
        $("#doctor_id-field")
            .prop("disabled", true);

        let specialisation =
            $("#doctor_id-field option:selected")
                .attr("data-specialisation");

        $("#specialisation-field")
            .val(specialisation || "");

        $("#status-field")
            .val($(this).data("status"));

        let sessions = $(this).data("sessions") || [];

        SCHEDULE_DAYS.forEach(function (day) {

            $('#sessions-' + day).empty();

            sessions
                .filter(s => s.day_of_week === day)
                .forEach(s => addSessionRow(day, s));

            refreshNoSessionsLabel(day);
        });

        $("#modal-title")
            .text("Edit Schedule");

        $("#showModal").modal("show");
    }
);

$(document).on(
    "click",
    ".deleteBtn",
    function () {

            let id =
                $(this).data("id");

            Swal.fire({

                title: "Are you sure?",

                text: "This record will be deleted.",

                icon: "warning",

                showCancelButton: true,

                confirmButtonColor: "#d33",

                cancelButtonColor: "#3085d6",

                confirmButtonText: "Yes, delete it!"
            })

                .then((result) => {

                    if (result.isConfirmed) {

                        $.ajax({

                            url:
                                "/doctor-schedules/delete/" + id,

                            type: "DELETE",

                            data: {

                                _token:
                                    $('meta[name="csrf-token"]')
                                        .attr('content')
                            },

                            success: function (response) {

                                Swal.fire({

                                    icon: "success",

                                    title: "Deleted",

                                    text: response.message
                                });

                                loadSchedules();
                            },

                            error: function (xhr) {

                                console.log(xhr.responseText);

                                Swal.fire({
                                    icon: "error",
                                    title: "Delete Failed",
                                    text: (xhr.responseJSON && xhr.responseJSON.message) || "Something went wrong."
                                });
                            }
                        });
                    }
                });
        }
    );


$(document).on('change', '#perPage', function () {

    scheduleDataTable
        .page.len($(this).val())
        .draw();
});

$(document).on('change', '#doctor_id-field', function () {

    let selectedOption = $(this).find('option:selected');

    let specialisation = selectedOption.attr('data-specialisation');

    $('#specialisation-field').val(specialisation || '');
});
/*
|--------------------------------------------------------------------------
| SAVE
|--------------------------------------------------------------------------
*/


$(document).on(
    "submit",
    "#scheduleForm",
    function (e) {

        e.preventDefault();

        let id = $("#id-field").val();

        let url =
            id
                ? "/doctor-schedules/update/" + id
                : "/doctor-schedules/add";

        let sessions = [];

        $('.session-row').each(function () {

            let row = $(this);
            let byAppointment = row.find('.session-by-appointment-field').is(':checked');

            sessions.push({
                id: row.find('.session-id-field').val() || null,
                day_of_week: row.data('day'),
                session_label: row.find('.session-label-field').val(),
                is_by_appointment: byAppointment ? 1 : 0,
                start_time: row.find('.session-start-field').val(),
                end_time: row.find('.session-end-field').val(),
                max_patient: row.find('.session-max-patient-field').val(),
            });
        });

        Swal.fire({
            title: "Saving....",
            text: "Please wait",
            allowOutsideClick: false,
            allowEscapeKey: false,
            showConfirmButton: false,
            didOpen: function () {
                Swal.showLoading();
            }
        });

        $.ajax({

            url: url,

            type: "POST",

            data: {

                doctor_id:
                    $("#doctor_id-field").val(),

                status:
                    $("#status-field").val(),

                sessions: sessions,

                _token:
                    $('meta[name="csrf-token"]').attr('content')
            },

            success: function (response) {

                Swal.fire({

                    icon: "success",

                    title: "Success",

                    text: response.message
                });

                $("#scheduleForm")[0].reset();
                $('.session-rows-container').empty();
                SCHEDULE_DAYS.forEach(day => refreshNoSessionsLabel(day));
                $("#doctor_id-field").prop("disabled", false);

                $("#showModal").modal("hide");

                loadSchedules();
            },

            error: function (xhr) {

                console.log(xhr.responseText);

                let message = "Something went wrong. Please try again.";

                if (xhr.status === 422 && xhr.responseJSON && xhr.responseJSON.errors) {
                    message = Object.values(xhr.responseJSON.errors).flat().join("\n");
                } else if (xhr.responseJSON && xhr.responseJSON.message) {
                    message = xhr.responseJSON.message;
                }

                Swal.fire({

                    icon: "error",

                    title: "Save Failed",

                    text: message
                });
            }
        });
    }
);

/*
|--------------------------------------------------------------------------
| ADD BUTTON RESET
|--------------------------------------------------------------------------
*/

$("#addDoctorBtn").click(function () {

    $("#scheduleForm")[0].reset();

    $("#id-field").val('');

    $('.session-rows-container').empty();
    SCHEDULE_DAYS.forEach(day => refreshNoSessionsLabel(day));

    $("#doctor_id-field").prop("disabled", false);

    $("#modal-title")
        .text("Add New Schedule");
});
$(document).ready(function () {

    loadSchedules();
    $('#doctor_id-field').trigger('change');

    SCHEDULE_DAYS.forEach(day => refreshNoSessionsLabel(day));
});
$(document).on(
    "keyup",
    "#customSearch",
    function () {

        if (scheduleDataTable) {

            scheduleDataTable
                .search($(this).val())
                .draw();
        }
    }
);

/*
|--------------------------------------------------------------------------
| UNAVAILABLE DATES (blackout exceptions on top of the recurring schedule)
|--------------------------------------------------------------------------
*/

let exceptionFlatpickr = null;
let manageBookingsFlatpickr = null;
let currentExceptionDoctorId = null;
let reassignQueue = [];
// 'blackout' = review opened for a date marked unavailable (rows default to
// Reassign); 'manual' = staff picked a date's bookings by hand without
// blocking it (rows default to Keep as is, so only the patients actually
// touched get moved / cancelled).
let reassignContext = 'blackout';

function loadExceptions() {

    if (!currentExceptionDoctorId) return;

    $('#exceptionList').html('<div class="text-muted small p-2">Loading...</div>');

    $.ajax({

        url: '/doctor-schedule-exceptions',

        type: 'GET',

        data: { doctor_id: currentExceptionDoctorId },

        success: function (response) {

            let rows = response.data || [];

            if (!rows.length) {
                $('#exceptionList').html(
                    '<div class="text-muted small p-2">No upcoming unavailable dates for this doctor.</div>'
                );
                return;
            }

            let html = '<ul class="list-group">';

            rows.forEach(function (row) {

                let bookedBadge = row.booked_count > 0
                    ? `<span class="badge bg-danger ms-2">${row.booked_count} booked</span>`
                    : '';

                html += `
                    <li class="list-group-item d-flex justify-content-between align-items-center">
                        <div>
                            <span class="fw-semibold">${row.exception_date}</span>
                            ${row.reason ? `<span class="text-muted small ms-2">${escapeAttr(row.reason)}</span>` : ''}
                            ${bookedBadge}
                        </div>
                        <div class="d-flex gap-2">
                            ${row.booked_count > 0 ? `
                            <button type="button" class="btn btn-sm btn-outline-primary manageExceptionBookingsBtn" data-date="${row.exception_date}">
                                <i class="ri-user-shared-line align-middle"></i> Manage bookings
                            </button>` : ''}
                            <button type="button" class="btn btn-sm btn-outline-success reEnableDateBtn" data-id="${row.id}">
                                <i class="ri-arrow-go-back-line align-middle"></i> Re-enable
                            </button>
                        </div>
                    </li>
                `;
            });

            html += '</ul>';

            $('#exceptionList').html(html);
        },

        error: function () {
            $('#exceptionList').html('<div class="text-danger small p-2">Failed to load.</div>');
        }
    });
}

$(document).on('click', '.unavailableDatesBtn', function () {

    currentExceptionDoctorId = $(this).data('doctor_id');

    $('#exceptionDoctorName').text($(this).data('doctor_name') || '');
    $('#exceptionDates').val('');
    $('#exceptionReason').val('');

    if (!exceptionFlatpickr) {

        exceptionFlatpickr = flatpickr('#exceptionDates', {
            mode: 'multiple',
            dateFormat: 'd-m-Y',
            minDate: 'today',
            allowInput: true
        });

    } else {

        exceptionFlatpickr.clear();
    }

    if (!manageBookingsFlatpickr) {

        manageBookingsFlatpickr = flatpickr('#manageBookingsDate', {
            dateFormat: 'd-m-Y',
            minDate: 'today',
            allowInput: true
        });

    } else {

        manageBookingsFlatpickr.clear();
    }

    loadExceptions();

    bootstrap.Modal.getOrCreateInstance(
        document.getElementById('exceptionModal')
    ).show();
});

$(document).on('submit', '#exceptionForm', function (e) {

    e.preventDefault();

    let selectedDates = exceptionFlatpickr ? exceptionFlatpickr.selectedDates : [];

    if (!selectedDates.length) {

        Swal.fire({
            icon: 'warning',
            title: 'Pick at least one date',
            text: 'Choose one or more dates to mark unavailable.'
        });

        return;
    }

    let dates = selectedDates.map(function (d) {
        let yyyy = d.getFullYear();
        let mm = String(d.getMonth() + 1).padStart(2, '0');
        let dd = String(d.getDate()).padStart(2, '0');
        return `${yyyy}-${mm}-${dd}`;
    });

    Swal.fire({
        title: "Saving....",
        text: "Please wait",
        allowOutsideClick: false,
        allowEscapeKey: false,
        showConfirmButton: false,
        didOpen: function () {
            Swal.showLoading();
        }
    });

    $.ajax({

        url: '/doctor-schedule-exceptions/add',

        type: 'POST',

        data: {
            doctor_id: currentExceptionDoctorId,
            dates: dates,
            reason: $('#exceptionReason').val(),
            _token: $('meta[name="csrf-token"]').attr('content')
        },

        success: function (response) {

            Swal.fire({
                icon: response.status ? 'success' : 'error',
                title: response.status ? 'Saved' : 'Error',
                text: response.message
            });

            $('#exceptionDates').val('');
            $('#exceptionReason').val('');
            if (exceptionFlatpickr) exceptionFlatpickr.clear();

            loadExceptions();

            if (response.reassignment_needed) {
                openReassignModal(response.affected_appointments);
            }
        },

        error: function (xhr) {

            let message = "Something went wrong. Please try again.";

            if (xhr.status === 422 && xhr.responseJSON && xhr.responseJSON.errors) {
                message = Object.values(xhr.responseJSON.errors).flat().join("\n");
            } else if (xhr.responseJSON && xhr.responseJSON.message) {
                message = xhr.responseJSON.message;
            }

            Swal.fire({
                icon: "error",
                title: "Save Failed",
                text: message
            });
        }
    });
});

/*
|--------------------------------------------------------------------------
| REASSIGN / CANCEL BOOKINGS (opened automatically after marking a
| blackout date with bookings, or by hand for any date without blocking it)
|--------------------------------------------------------------------------
*/

function rowHasPick(item) {
    return !!(item.new_date && item.new_time && item.new_session_id);
}

function reassignStatusBadge(item) {

    if (item.has_invoice) {
        return '<span class="badge bg-secondary" title="Already invoiced -- change it from the invoice instead">Invoiced</span>';
    }

    if (item.action === 'cancel') {
        return '<span class="badge bg-danger">Will cancel</span>';
    }

    if (item.action === 'keep') {
        return '<span class="badge bg-light text-dark border">Keep</span>';
    }

    return rowHasPick(item)
        ? '<span class="badge bg-success">Ready</span>'
        : '<span class="badge bg-warning text-dark">Needs pick</span>';
}

function reassignRowHtml(row) {

    let slotOption = row.new_time && row.new_session_id
        ? `<option value="${row.new_session_id}|${row.new_time}" selected>${escapeAttr(row.suggested_time_display || row.new_time)}</option>`
        : '<option value="">-- pick a date first --</option>';

    let lockInputs = row.has_invoice || row.action !== 'reassign';

    let rowClass = row.action === 'cancel' ? 'table-danger' : '';

    let actionOptions = ['keep', 'reassign', 'cancel'].map(function (value) {
        let label = { keep: 'Keep as is', reassign: 'Reassign', cancel: 'Cancel appointment' }[value];
        return `<option value="${value}" ${row.action === value ? 'selected' : ''}>${label}</option>`;
    }).join('');

    return `
        <tr data-appointment-id="${row.appointment_id}" class="${rowClass}">
            <td>
                ${escapeAttr(row.patient_name)}
                <div class="text-muted small">${escapeAttr(row.patient_mobile_no)}</div>
            </td>
            <td>${row.old_date}<br><span class="text-muted small">${row.old_time_display}</span></td>
            <td>
                <select class="form-select form-select-sm reassignActionSelect" ${row.has_invoice ? 'disabled' : ''}>
                    ${actionOptions}
                </select>
            </td>
            <td>
                <input type="date" class="form-control form-control-sm reassignDateInput"
                       min="${todayYmd()}" value="${row.new_date || ''}" ${lockInputs ? 'disabled' : ''}>
            </td>
            <td>
                <select class="form-select form-select-sm reassignSlotSelect" ${lockInputs ? 'disabled' : ''}>
                    ${slotOption}
                </select>
            </td>
            <td class="reassignStatusCell">${reassignStatusBadge(row)}</td>
        </tr>
    `;
}

function todayYmd() {
    let d = new Date();
    return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
}

function renderReassignSummary() {

    let total = reassignQueue.length;
    let cancelled = reassignQueue.filter(r => r.action === 'cancel').length;
    let kept = reassignQueue.filter(r => r.action === 'keep').length;
    let ready = reassignQueue.filter(r => r.action === 'reassign' && rowHasPick(r)).length;

    $('#reassignCountTotal').text(total);
    $('#reassignCountSuggested').text(ready);
    $('#reassignCountManual').text(total - cancelled - kept - ready);
    $('#reassignCountCancel').text(cancelled);
    $('#reassignCountKeep').text(kept);
}

/**
 * @param {Array}  affectedAppointments rows from suggestReassignments()
 * @param {string} context 'blackout' | 'manual'
 * @param {string} dateLabel date shown in the heading (manual mode)
 */
function openReassignModal(affectedAppointments, context, dateLabel) {

    reassignContext = context || 'blackout';

    let defaultAction = reassignContext === 'manual' ? 'keep' : 'reassign';

    reassignQueue = affectedAppointments.map(function (row) {
        return Object.assign({}, row, {
            action: row.has_invoice ? 'keep' : defaultAction,
            new_date: row.suggested_date,
            new_time: row.suggested_time,
            new_session_id: row.suggested_session_id
        });
    });

    $('#reassignDoctorName').text($('#exceptionDoctorName').text());

    if (reassignContext === 'manual') {

        $('#reassignModalHeading').text('Manage Bookings on ' + (dateLabel || ''));
        $('#reassignModalIntro').text(
            'This date stays open for booking. Every patient is set to "Keep as is" -- change the Action ' +
            'for only the patients you want to reassign or cancel. Each row is pre-filled with the next ' +
            'available slot if you choose Reassign. Nothing is changed or sent until you click "Confirm & Notify".'
        );

    } else {

        $('#reassignModalHeading').text('Reassign Affected Appointments');
        $('#reassignModalIntro').text(
            'Each row below is pre-filled with the next available slot for that patient. ' +
            'Review and adjust any row before confirming -- nothing is changed or sent until ' +
            'you click "Confirm & Notify".'
        );
    }

    $('#reassignSetAll').val('');

    let html = reassignQueue.map(reassignRowHtml).join('');
    $('#reassignTableBody').html(html);

    renderReassignSummary();

    bootstrap.Modal.getOrCreateInstance(
        document.getElementById('reassignModal')
    ).show();
}

function applyReassignAction(row, queueItem, action) {

    if (queueItem.has_invoice) return;

    queueItem.action = action;

    row.find('.reassignActionSelect').val(action);
    row.find('.reassignDateInput, .reassignSlotSelect').prop('disabled', action !== 'reassign');
    row.toggleClass('table-danger', action === 'cancel');
    row.find('.reassignStatusCell').html(reassignStatusBadge(queueItem));
}

$(document).on('change', '.reassignActionSelect', function () {

    let row = $(this).closest('tr');
    let queueItem = reassignQueue.find(r => r.appointment_id === row.data('appointment-id'));
    if (!queueItem) return;

    applyReassignAction(row, queueItem, $(this).val());
    renderReassignSummary();
});

$(document).on('change', '#reassignSetAll', function () {

    let action = $(this).val();
    if (!action) return;

    $('#reassignTableBody tr').each(function () {
        let row = $(this);
        let queueItem = reassignQueue.find(r => r.appointment_id === row.data('appointment-id'));
        if (queueItem) applyReassignAction(row, queueItem, action);
    });

    renderReassignSummary();
});

/*
| Load a date's Booked appointments into the review modal WITHOUT marking the
| date unavailable (manual), or for an already-blocked date (blackout).
*/
function loadDateBookings(dateYmd, context) {

    Swal.fire({
        title: "Loading bookings....",
        text: "Please wait",
        allowOutsideClick: false,
        allowEscapeKey: false,
        showConfirmButton: false,
        didOpen: function () {
            Swal.showLoading();
        }
    });

    $.ajax({
        url: '/doctor-appointments/date-bookings',
        type: 'POST',
        data: {
            doctor_id: currentExceptionDoctorId,
            appointment_date: dateYmd,
            _token: $('meta[name="csrf-token"]').attr('content')
        },
        success: function (response) {

            let rows = (response && response.data) || [];

            if (!rows.length) {
                Swal.fire({
                    icon: 'info',
                    title: 'No bookings',
                    text: `There are no booked appointments for this doctor on ${dateYmd}.`
                });
                return;
            }

            Swal.close();
            openReassignModal(rows, context, dateYmd);
        },
        error: function (xhr) {

            let message = "Unable to load bookings. Please try again.";

            if (xhr.status === 422 && xhr.responseJSON && xhr.responseJSON.errors) {
                message = Object.values(xhr.responseJSON.errors).flat().join("\n");
            }

            Swal.fire({ icon: "error", title: "Failed", text: message });
        }
    });
}

$(document).on('click', '#manageBookingsBtn', function () {

    let selected = manageBookingsFlatpickr ? manageBookingsFlatpickr.selectedDates : [];

    if (!selected.length) {
        Swal.fire({
            icon: 'warning',
            title: 'Pick a date',
            text: 'Choose the date whose bookings you want to reschedule or cancel.'
        });
        return;
    }

    let d = selected[0];
    let ymd = `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;

    loadDateBookings(ymd, 'manual');
});

$(document).on('click', '.manageExceptionBookingsBtn', function () {
    loadDateBookings($(this).data('date'), 'blackout');
});

$(document).on('change', '.reassignDateInput', function () {

    let row = $(this).closest('tr');
    let appointmentId = row.data('appointment-id');
    let newDate = $(this).val();
    let select = row.find('.reassignSlotSelect');
    let statusCell = row.find('.reassignStatusCell');

    let queueItem = reassignQueue.find(r => r.appointment_id === appointmentId);
    if (!queueItem) return;

    if (!newDate) {
        queueItem.new_date = null;
        queueItem.new_time = null;
        queueItem.new_session_id = null;
        select.html('<option value="">-- pick a date first --</option>');
        statusCell.html(reassignStatusBadge(queueItem));
        renderReassignSummary();
        return;
    }

    select.html('<option value="">Loading...</option>');

    $.ajax({
        url: '/doctor-appointments/get-slots',
        type: 'POST',
        data: {
            doctor_id: currentExceptionDoctorId,
            appointment_date: newDate,
            _token: $('meta[name="csrf-token"]').attr('content')
        },
        success: function (slots) {

            if (!slots || !slots.length) {
                select.html('<option value="">-- no slots on this date --</option>');

                // Tell the user if this date is itself a disabled
                // (unavailable) date for the doctor, not just fully booked.
                $.post('/doctor-appointments/check-date-availability', {
                    doctor_id: currentExceptionDoctorId,
                    appointment_date: newDate,
                    _token: $('meta[name="csrf-token"]').attr('content')
                }).done(function (res) {
                    if (res && res.unavailable && row.find('.reassignDateInput').val() === newDate) {
                        select.html('<option value="">-- doctor unavailable on this date --</option>');
                        Swal.fire({
                            icon: 'warning',
                            title: 'Doctor Not Available',
                            text: `This doctor's schedule is disabled on ${newDate}. Please pick a different date.`
                        });
                    }
                });

                queueItem.new_date = newDate;
                queueItem.new_time = null;
                queueItem.new_session_id = null;
                statusCell.html(reassignStatusBadge(queueItem));
                renderReassignSummary();
                return;
            }

            let options = slots.map(function (slot) {
                return `<option value="${slot.session_id}|${slot.value}">${escapeAttr(slot.display)}</option>`;
            }).join('');

            select.html(options);

            let first = slots[0];
            queueItem.new_date = newDate;
            queueItem.new_time = first.value;
            queueItem.new_session_id = first.session_id;
            statusCell.html(reassignStatusBadge(queueItem));
            renderReassignSummary();
        },
        error: function () {
            select.html('<option value="">-- failed to load slots --</option>');
        }
    });
});

$(document).on('change', '.reassignSlotSelect', function () {

    let row = $(this).closest('tr');
    let appointmentId = row.data('appointment-id');
    let queueItem = reassignQueue.find(r => r.appointment_id === appointmentId);
    if (!queueItem) return;

    let parts = $(this).val().split('|');
    queueItem.new_session_id = parts[0] || null;
    queueItem.new_time = parts[1] || null;

    row.find('.reassignStatusCell').html(reassignStatusBadge(queueItem));
    renderReassignSummary();
});

$(document).on('click', '#confirmReassignBtn', function () {

    let toCancel = reassignQueue.filter(r => r.action === 'cancel' && !r.has_invoice);
    let ready = reassignQueue.filter(r => r.action === 'reassign' && !r.has_invoice && rowHasPick(r));
    let skipped = reassignQueue.filter(r => r.action === 'reassign' && !r.has_invoice && !rowHasPick(r));
    let kept = reassignQueue.filter(r => r.action === 'keep' || r.has_invoice);

    if (!ready.length && !toCancel.length) {
        Swal.fire({
            icon: 'warning',
            title: 'Nothing to do',
            text: 'Set at least one patient to Reassign (with a date and slot) or Cancel appointment first.'
        });
        return;
    }

    let proceed = function () {

        Swal.fire({
            title: "Saving....",
            text: "Please wait",
            allowOutsideClick: false,
            allowEscapeKey: false,
            showConfirmButton: false,
            didOpen: function () {
                Swal.showLoading();
            }
        });

        $.ajax({
            url: '/doctor-appointments/bulk-reassign',
            type: 'POST',
            data: {
                doctor_id: currentExceptionDoctorId,
                assignments: ready.map(function (r) {
                    return {
                        appointment_id: r.appointment_id,
                        new_date: r.new_date,
                        new_time: r.new_time,
                        new_session_id: r.new_session_id
                    };
                }),
                cancellations: toCancel.map(r => r.appointment_id),
                context: reassignContext,
                _token: $('meta[name="csrf-token"]').attr('content')
            },
            success: function (response) {

                Swal.fire({
                    icon: (response.failed && response.failed.length) ? 'warning' : 'success',
                    title: 'Done',
                    text: response.message
                });

                bootstrap.Modal.getInstance(document.getElementById('reassignModal')).hide();
                loadExceptions();
            },
            error: function (xhr) {

                let message = xhr.responseJSON && xhr.responseJSON.message
                    ? xhr.responseJSON.message
                    : "Something went wrong. Please try again.";

                Swal.fire({ icon: "error", title: "Reassign Failed", text: message });
            }
        });
    };

    // Always confirm -- this moves/cancels real bookings and WhatsApps patients.
    let lines = [];
    if (ready.length) lines.push(`${ready.length} will be reassigned`);
    if (toCancel.length) lines.push(`${toCancel.length} will be cancelled`);

    let leftAsIs = skipped.length + kept.length;
    if (leftAsIs) {
        lines.push(
            reassignContext === 'manual'
                ? `${leftAsIs} will be left as booked`
                : `${leftAsIs} will be left on the unavailable date`
        );
    }
    if (skipped.length) {
        lines.push(`(${skipped.length} set to Reassign have no date/slot picked)`);
    }

    Swal.fire({
        icon: (skipped.length || (leftAsIs && reassignContext !== 'manual')) ? 'warning' : 'question',
        title: 'Confirm changes?',
        html: lines.map(l => escapeAttr(l)).join('<br>') + '<br><br>Affected patients will be notified via WhatsApp.',
        showCancelButton: true,
        confirmButtonText: 'Yes, confirm'
    }).then(function (result) {
        if (result.isConfirmed) proceed();
    });
});

$(document).on('click', '.reEnableDateBtn', function () {

    let id = $(this).data('id');

    Swal.fire({

        title: "Re-enable this date?",

        text: "Appointments will be bookable on this date again.",

        icon: "warning",

        showCancelButton: true,

        confirmButtonColor: "#0ab39c",

        cancelButtonColor: "#f06548",

        confirmButtonText: "Yes, re-enable"

    }).then(function (result) {

        if (!result.isConfirmed) return;

        $.ajax({

            url: '/doctor-schedule-exceptions/delete/' + id,

            type: 'DELETE',

            data: {
                _token: $('meta[name="csrf-token"]').attr('content')
            },

            success: function (response) {

                Swal.fire({
                    icon: response.status ? 'success' : 'error',
                    title: response.status ? 'Re-enabled' : 'Error',
                    text: response.message
                });

                loadExceptions();
            },

            error: function () {

                Swal.fire({
                    icon: "error",
                    title: "Failed",
                    text: "Unable to re-enable this date."
                });
            }
        });
    });
});
