"use strict";

$(function () {

    loadDoctorsBySpecialisation();

    validateAppointmentDate();

    initializePatientDropdown();
    flatpickr("#appointment_date", {

        dateFormat: "d-m-Y",

        minDate: "today",

        allowInput: true
    });

    saveAppointment();

});

/*
|--------------------------------------------------------------------------
| Load Doctors By Specialisation
|--------------------------------------------------------------------------
*/

function loadDoctorsBySpecialisation() {

    $('#specialisation_id').on('change', function () {

        let specialisation_id = $(this).val();

        $('#doctorListDiv').html('');

        if (specialisation_id) {

            $.ajax({

                url: '/doctor-appointments/get-doctors-by-specialisation',

                type: 'POST',

                data: {

                    specialisation_id: specialisation_id,

                    _token: $('meta[name="csrf-token"]').attr('content')
                },

                success: function (response) {

                    let html = '';

                    response.forEach(function (doctor) {

                        // Split the server's "<b>Day:</b> times | ..." summary into day chips.
                        let scheduleHtml = '';
                        (doctor.schedule_summary || '')
                            .split(/<br\s*\/?>|(?:\s|&nbsp;)*\|(?:\s|&nbsp;)*/i)
                            .forEach(function (entry) {
                                let m = entry.match(/<b>\s*([^<:]+):?\s*<\/b>\s*(.*)/i);
                                if (m) {
                                    scheduleHtml += `
                                        <span class="doc-day-chip">
                                            <span class="doc-day-name">${m[1].trim().substring(0, 3)}</span>
                                            <span class="doc-day-time">${m[2].trim()}</span>
                                        </span>`;
                                }
                            });
                        if (!scheduleHtml) {
                            scheduleHtml = '<span class="text-muted small fst-italic">Schedule not available</span>';
                        }

                        // Booked patients per upcoming date (today onwards, cancelled excluded).
                        let todayIso = (function () {
                            let d = new Date();
                            return d.getFullYear() + '-' +
                                String(d.getMonth() + 1).padStart(2, '0') + '-' +
                                String(d.getDate()).padStart(2, '0');
                        })();
                        let bookingsHtml = '';
                        (doctor.booking_counts || []).forEach(function (b) {
                            let p = String(b.date).substring(0, 10).split('-');
                            let dt = new Date(p[0], p[1] - 1, p[2]);
                            let label = dt.toLocaleDateString('en-GB', { day: '2-digit', month: 'short' }) +
                                ', ' + dt.toLocaleDateString('en-US', { weekday: 'short' });
                            let isToday = String(b.date).substring(0, 10) === todayIso;
                            bookingsHtml += `
                                <span class="doc-book-chip${isToday ? ' is-today' : ''}" title="${b.total} patient(s) booked">
                                    <span class="doc-book-date">${isToday ? 'Today' : label}</span>
                                    <span class="doc-book-count">${b.total}</span>
                                </span>`;
                        });
                        if (!bookingsHtml) {
                            bookingsHtml = '<span class="text-muted small fst-italic">No upcoming bookings</span>';
                        }

                        html += `

                            <div class="col-xl-4 col-md-6 mb-4">

                                <div class="doc-card h-100">

                                    <div class="doc-card-head">
                                        <i class="ri-stethoscope-line doc-card-watermark"></i>
                                        <h5 class="doc-card-name">${doctor.doctor_name}</h5>
                                        <span class="doc-card-spec">
                                            <i class="ri-hospital-line me-1"></i>${doctor.specialisation.category}
                                        </span>
                                    </div>

                                    <div class="doc-card-body">

                                        <div class="doc-card-qual">
                                            <i class="ri-graduation-cap-line"></i>
                                            <span>${doctor.qualification || '&mdash;'}</span>
                                        </div>

                                        <div class="doc-card-label">
                                            <i class="ri-calendar-schedule-line me-1"></i>Available On
                                        </div>
                                        <div class="doc-card-days">
                                            ${scheduleHtml}
                                        </div>

                                        <div class="doc-card-label">
                                            <i class="ri-user-follow-line me-1"></i>Patients Booked
                                        </div>
                                        <div class="doc-card-days">
                                            ${bookingsHtml}
                                        </div>

                                        <div class="row g-2 mt-auto">
                                            <div class="col-6">
                                                <div class="doc-stat doc-stat-exp">
                                                    <div class="doc-stat-label">Experience</div>
                                                    <div class="doc-stat-value">${doctor.experience_years ?? 0} <small>Yrs</small></div>
                                                </div>
                                            </div>
                                            <div class="col-6">
                                                <div class="doc-stat doc-stat-fee">
                                                    <div class="doc-stat-label">Consultation Fee</div>
                                                    <div class="doc-stat-value">&#8377;${Number(doctor.consultation_fee_total ?? 0).toFixed(2)}</div>
                                                </div>
                                            </div>
                                        </div>

                                        <button
                                            class="btn doc-book-btn bookAppointmentBtn w-100 mt-3"
                                            data-id="${doctor.id}"
                                            data-name="${doctor.doctor_name}"
                                        >
                                            <i class="ri-calendar-check-fill"></i>
                                            <span>Book Appointment</span>
                                            <i class="ri-arrow-right-line doc-book-arrow"></i>
                                        </button>

                                    </div>

                                </div>

                            </div>
                        `;
                    });

                    $('#doctorListDiv').html(html);
                }
            });
        }
    });
}

/*
|--------------------------------------------------------------------------
| Open Appointment Modal
|--------------------------------------------------------------------------
*/

$(document).on('click', '.bookAppointmentBtn', function () {

    let doctor_id = $(this).data('id');

    let doctor_name = $(this).data('name');

    $('#doctor_id').val(doctor_id);

    $('#doctor_name').val(doctor_name);

    $('#appointmentModal').modal('show');

    loadDoctorDays(doctor_id);
});

/*
|--------------------------------------------------------------------------
| Load Doctor Available Days
|--------------------------------------------------------------------------
*/

function loadDoctorDays(doctor_id) {

    $.ajax({

        url: '/doctor-appointments/get-available-days',

        type: 'POST',

        data: {

            doctor_id: doctor_id,

            _token: $('meta[name="csrf-token"]').attr('content')
        },

        success: function (response) {

            $('#appointment_day').empty();

            $('#appointment_day').append(
                '<option value="">Select Day</option>'
            );

            response.forEach(function (day) {

                $('#appointment_day').append(
                    '<option value="' + day + '">' +
                    day +
                    '</option>'
                );
            });
        }
    });
}

/*
|--------------------------------------------------------------------------
| Validate Appointment Date
|--------------------------------------------------------------------------
*/

function validateAppointmentDate() {

    $('#appointment_date').on('change', function () {

        let selectedDay = $('#appointment_day').val();

        if (!selectedDay) {

            alert('Please select appointment day.');

            $('#appointment_date').val('');

            return;
        }

        let parts = $(this).val().split('-');

        let selectedDate = new Date(
            parts[2],
            parts[1] - 1,
            parts[0]
        );

        let actualDay = selectedDate.toLocaleDateString(
            'en-US',
            {
                weekday: 'long'
            }
        );

        if (
            selectedDay.toLowerCase() !==
            actualDay.toLowerCase()
        ) {

            Swal.fire({

                icon: 'warning',

                title: 'Invalid Appointment Date',

                html:
                    '<div class="fs-15">' +
                    'Selected date does not match the doctor\'s available day.' +
                    '</div>',

                confirmButtonColor: '#f7b84b',

                background: '#fff',

                customClass: {

                    popup: 'shadow-lg rounded-4',

                    title: 'fw-bold text-warning',

                    confirmButton: 'px-4'
                }
            });

            $('#appointment_date').val('');

            $('#appointment_time').empty();

            $('#appointment_time').append(
                '<option value="">Select Slot</option>'
            );

            return;
        }

        loadAvailableSlots();

        loadTotalPatients();
    });
}

/*
|--------------------------------------------------------------------------
| Appointment Day Change
|--------------------------------------------------------------------------
*/

$('#appointment_day').on('change', function () {

    $('#appointment_time').empty();

    $('#appointment_time').append(
        '<option value="">Select Slot</option>'
    );

    $('#appointment_date').val('');
});

/*
|--------------------------------------------------------------------------
| Mobile Number Validation -- digits only, max 10 (same restriction used on
| the public appointment booking page and diagnostic invoice patient search)
|--------------------------------------------------------------------------
*/

$('#patient_mobile_no').on('input', function () {

    this.value = this.value.replace(/\D/g, '').substring(0, 10);
});

/*
|--------------------------------------------------------------------------
| Patient Mobile Search
|--------------------------------------------------------------------------
*/

$('#patient_mobile_no').on('keyup', function () {

    let mobile_no = $(this).val();

    if (mobile_no.length >= 10) {

        $.ajax({

            url: '/doctor-appointments/get-patients-by-mobile',

            type: 'POST',

            data: {

                mobile_no: mobile_no,

                _token: $('meta[name="csrf-token"]').attr('content')
            },

            success: function (response) {

                $('#patient_search').empty();

                $('#patient_search').append(
                    '<option value=""></option>'
                );

                response.forEach(function (patient) {

                    let option = new Option(
                        patient.patient_name,
                        patient.patient_name,
                        false,
                        false
                    );
                    $(option).attr(
                        'data-patient-id',
                        patient.id
                    );

                    $(option).attr(
                        'data-patient-code',
                        patient.patient_id
                    );

                    $('#patient_search').append(option);
                });

                $('#patient_search').trigger('change');
            }
        });
    }
});
/*
|--------------------------------------------------------------------------
| Load Patients In History Dropdown
|--------------------------------------------------------------------------
*/

$('#patient_mobile_no').on('keyup', function () {

    let mobile_no = $(this).val();

    if (mobile_no.length >= 10) {

        $.ajax({

            url: '/doctor-appointments/get-patients-by-mobile',

            type: 'POST',

            data: {

                mobile_no: mobile_no,

                _token: $('meta[name="csrf-token"]').attr('content')
            },

            success: function (response) {

                $('#history_patient_id').empty();

                $('#history_patient_id').append(
                    '<option value="">Select Patient</option>'
                );

                response.forEach(function (patient) {

                    $('#history_patient_id').append(

                        '<option value="' + patient.id + '">' +

                        patient.patient_name +

                        '</option>'
                    );
                });
            }
        });
    }
});

/*
|--------------------------------------------------------------------------
| Patient Appointment History
|--------------------------------------------------------------------------
*/

$('#history_patient_id').on('change', function () {

    let patient_id = $(this).val();

    if (patient_id === '') {

        return;
    }

    $.ajax({

        url: '/doctor-appointments/get-patient-appointments',

        type: 'POST',

        data: {

            mobile_no: $('#patient_mobile_no').val(),

            patient_name: $('#history_patient_id option:selected').text(),

            _token: $('meta[name="csrf-token"]').attr('content')
        },

        success: function (response) {

            let html = '';

            if (response.length > 0) {

                response.forEach(function (appointment) {

                    html += `

                        <tr>
                            <td>
                                ${appointment.patient_name}
                            </td>
                            <td>
                                ${formatDate(appointment.appointment_date)}
                            </td>
                            <td>
                                ${appointment.appointment_time}
                            </td>
                            <td>
                                ${appointment.doctor_name}
                            </td>

                            

                        </tr>
                    `;
                });

            } else {

                html = `

                    <tr>

                        <td colspan="4"
                            class="text-center text-muted">

                            No Records Found

                        </td>

                    </tr>
                `;
            }

            $('#patientHistoryTbody').html(html);
        }
    });
});
/*
|--------------------------------------------------------------------------
| Patient Change
|--------------------------------------------------------------------------
*/

$('#patient_search').on('change', function () {

    let selectedOption = $('#patient_search option:selected');

    let patientDbId = selectedOption.attr('data-patient-id');

    let patientCode = selectedOption.attr('data-patient-code');

    $('#display_patient_id').val(patientCode ?? '');
    $('#patient_db_id').val(patientDbId ?? '');

    // Only visible once a real existing patient is actually linked --
    // this is the operator's way out if that link was picked by mistake.
    $('#clearPatientSelectionWrap').toggle(!!patientDbId);

    // No match picked (cleared, or nothing typed yet) -- leave whatever
    // the operator has already typed into #patient_name/#patient_age/
    // #patient_gender alone rather than wiping it out from under them.
    if (!patientDbId) {

        return;
    }

    // Pre-fill from the matched patient -- #patient_name stays a plain,
    // independently editable text field from here on, so correcting a
    // spelling mistake never breaks the link to this same patient record
    // (patient_db_id, not the name text, is what identifies them to the
    // server).
    $('#patient_name').val(selectedOption.text());

    $.ajax({

        url: '/doctor-appointments/get-patient-details',

        type: 'POST',

        data: {

            patient_id: patientDbId,

            mobile_no: $('#patient_mobile_no').val(),

            _token: $('meta[name="csrf-token"]').attr('content')
        },

        success: function (patient) {

            $('#patient_age').val(patient.age_years_now ?? patient.age ?? '');
            $('#patient_age_months').val(patient.age_years_now == null ? '' : (patient.age_months_now ?? 0));

            $('#patient_gender').val(patient.gender);
        }
    });
});
/*
|--------------------------------------------------------------------------
| Clear An Accidentally-Selected Patient
|--------------------------------------------------------------------------
| Detaches #patient_name from the wrongly-picked existing patient record
| entirely -- without this, typing over the name after a mis-click still
| carries the old patient_db_id along, silently renaming that patient
| instead of registering a new one.
*/

$(document).on('click', '#clearPatientSelectionBtn', function () {

    $('#patient_search').val(null).trigger('change.select2');

    $('#patient_db_id').val('');
    $('#display_patient_id').val('');
    $('#patient_name').val('');
    $('#patient_age').val('');
    $('#patient_age_months').val('');
    $('#patient_gender').val('');

    $('#clearPatientSelectionWrap').hide();

    $('#patient_name').trigger('focus');
});
/*
|--------------------------------------------------------------------------
| Initialize Patient Dropdown
|--------------------------------------------------------------------------
*/

function initializePatientDropdown() {

    $('#patient_search').select2({

        dropdownParent: $('#appointmentModal'),

        placeholder: 'Search by mobile number above, then pick a match',

        width: '100%',

        allowClear: true,

        minimumInputLength: 0
    });
}

/*
|--------------------------------------------------------------------------
| Load Available Slots
|--------------------------------------------------------------------------
*/

function loadAvailableSlots() {

    let doctor_id = $('#doctor_id').val();

    let appointment_date = convertToMysqlDate(
        $('#appointment_date').val()
    );

    if (doctor_id && appointment_date) {

        $.ajax({

            url: '/doctor-appointments/get-slots',

            type: 'POST',

            data: {

                doctor_id: doctor_id,

                appointment_date: appointment_date,

                _token: $('meta[name="csrf-token"]').attr('content')
            },

            success: function (response) {

                $('#appointment_time').empty();

                $('#appointment_time').append(
                    '<option value="">Select Slot</option>'
                );

                // No slots could just mean "fully booked" -- ask whether
                // the doctor was actually marked unavailable on this date
                // so the user gets told why, instead of an empty list.
                if (!response.length) {
                    alertIfDoctorUnavailable(doctor_id, appointment_date);
                    return;
                }

                response.forEach(function (slot) {

                    $('#appointment_time').append(
                        '<option value="' +
                        slot.value +
                        '" data-session-id="' +
                        slot.session_id +
                        '">' +
                        slot.display +
                        '</option>'
                    );
                });
            }
        });
    }
}

/*
|--------------------------------------------------------------------------
| Doctor Unavailable (blackout date) Alert
|--------------------------------------------------------------------------
*/

function alertIfDoctorUnavailable(doctor_id, appointment_date) {

    $.ajax({

        url: '/doctor-appointments/check-date-availability',

        type: 'POST',

        data: {

            doctor_id: doctor_id,

            appointment_date: appointment_date,

            _token: $('meta[name="csrf-token"]').attr('content')
        },

        success: function (response) {

            if (!response || !response.unavailable) {

                $('#appointment_time').append(
                    '<option value="" disabled>No slots available on this date</option>'
                );

                return;
            }

            // The user may have picked another doctor/date while this
            // request was in flight -- only alert for the current pick.
            if (
                $('#doctor_id').val() != doctor_id ||
                convertToMysqlDate($('#appointment_date').val()) !== appointment_date
            ) {
                return;
            }

            let dateLabel = $('#appointment_date').val();

            let reasonHtml = response.reason
                ? '<div class="mt-2 text-muted"><b>Reason:</b> ' +
                  $('<div>').text(response.reason).html() +
                  '</div>'
                : '';

            Swal.fire({

                icon: 'error',

                title: 'Doctor Not Available',

                html:
                    '<div class="fs-15">' +
                    'The doctor\'s schedule has been disabled for <b>' +
                    $('<div>').text(dateLabel).html() +
                    '</b> due to non-availability of the doctor. ' +
                    'Please choose a different date.' +
                    '</div>' +
                    reasonHtml,

                confirmButtonColor: '#f06548',

                customClass: {

                    popup: 'shadow-lg rounded-4',

                    title: 'fw-bold text-danger',

                    confirmButton: 'px-4'
                }
            });

            $('#appointment_date').val('');
        }
    });
}

/*
|--------------------------------------------------------------------------
| Load Total Patients
|--------------------------------------------------------------------------
*/

function loadTotalPatients() {

    let doctor_id = $('#doctor_id').val();

    let appointment_date = convertToMysqlDate(
        $('#appointment_date').val()
    );

    if (doctor_id && appointment_date) {

        $.ajax({

            url: '/doctor-appointments/get-total-patients',

            type: 'POST',

            data: {

                doctor_id: doctor_id,

                appointment_date: appointment_date,

                _token: $('meta[name="csrf-token"]').attr('content')
            },

            success: function (response) {

                $('#totalPatientCount').html(
                    'Total Patients Booked : ' +
                    response.total_patients
                );
            }
        });
    }
}
/*
|--------------------------------------------------------------------------
| Format Date DD-MM-YYYY
|--------------------------------------------------------------------------
*/

function formatDate(dateString) {

    let date = new Date(dateString);

    let day = String(date.getDate()).padStart(2, '0');

    let month = String(date.getMonth() + 1).padStart(2, '0');

    let year = date.getFullYear();

    return day + '-' + month + '-' + year;
}
/*
|--------------------------------------------------------------------------
| Convert DD-MM-YYYY To YYYY-MM-DD
|--------------------------------------------------------------------------
*/

function convertToMysqlDate(dateString) {

    let parts = dateString.split('-');

    return parts[2] + '-' + parts[1] + '-' + parts[0];
}
/*
|--------------------------------------------------------------------------
| Save Appointment
|--------------------------------------------------------------------------
*/

// Set once the operator confirms a near-match name is a genuinely new patient,
// so the re-submit isn't asked again. Cleared when the booking succeeds/fails.
let confirmNewPatient = false;

function saveAppointment() {

    $('#saveAppointmentBtn').off('click').on('click', function () {

        // Age, gender, and remarks are the only optional fields on this
        // form -- every other field must be filled before an appointment
        // can be saved. display_patient_id is deliberately excluded: it's
        // read-only and stays blank for a brand new patient (their real
        // patient ID is generated when the appointment itself is created).
        let hasPatientName = $('#patient_name').val().trim().length > 0;

        let missing = [];

        if (!$('#appointment_day').val()) missing.push('Available Day');
        if (!$('#appointment_date').val()) missing.push('Appointment Date');
        if (!$('#appointment_time').val()) missing.push('Available Slot');
        if (!$('#patient_mobile_no').val()) missing.push('Mobile Number');
        if (!hasPatientName) missing.push('Patient Name');

        if (missing.length) {

            Swal.fire({
                icon: 'warning',
                title: 'Please fill in the required fields',
                text: missing.join(', ')
            });

            return;
        }

        let btn = $(this);

        btn.prop('disabled', true);

        Swal.fire({
            title: 'Saving....',
            text: 'Please wait',
            allowOutsideClick: false,
            allowEscapeKey: false,
            showConfirmButton: false,
            didOpen: function () {
                Swal.showLoading();
            }
        });

        $.ajax({

            url: '/doctor-appointments',

            type: 'POST',

            data: {

                doctor_id: $('#doctor_id').val(),

                doctor_schedule_session_id: $('#appointment_time option:selected')
                    .attr('data-session-id'),

                patient_id: $('#patient_db_id').val(),

                patient_name: $('#patient_name').val(),

                patient_mobile_no:
                    $('#patient_mobile_no').val(),

                patient_age:
                    $('#patient_age').val(),

                patient_age_months:
                    $('#patient_age_months').val(),

                patient_gender:
                    $('#patient_gender').val(),

                appointment_day:
                    $('#appointment_day').val(),

                appointment_date:
                    convertToMysqlDate(
                        $('#appointment_date').val()
                    ),

                appointment_time:
                    $('#appointment_time').val(),

                remarks:
                    $('#remarks').val(),

                confirm_slot_change:
                    $('#confirm_slot_change').val(),

                confirm_new_patient: confirmNewPatient ? 1 : '',
                _token:
                    $('meta[name="csrf-token"]').attr('content')
            },

            success: function (response) {

                // The typed name is a near miss of someone already on this
                // mobile number -- usually the same person typed differently.
                // Let the operator pick that patient (the form then carries
                // the existing patient's own name and ID) or say it really
                // is someone new.
                if (response.status === 'similar_patient') {

                    let options = {};

                    response.patients.forEach(function (p) {
                        options[p.id] = p.patient_name + ' (' + p.patient_id +
                            (p.age ? ', ' + p.age : '') + (p.gender ? ', ' + p.gender : '') + ')';
                    });

                    options['new'] = 'None of these - register "' + $('#patient_name').val().trim() + '" as a new patient';

                    Swal.fire({
                        icon: 'question',
                        title: 'Is this an existing patient?',
                        text: response.message,
                        input: 'select',
                        inputOptions: options,
                        inputValue: String(response.patients[0].id),
                        showCancelButton: true,
                        confirmButtonText: 'Continue',
                        confirmButtonColor: '#405189',
                        cancelButtonColor: '#f06548'
                    }).then((result) => {

                        if (!result.isConfirmed) {

                            btn.prop('disabled', false);
                            return;
                        }

                        if (result.value === 'new') {

                            confirmNewPatient = true;

                        } else {

                            let chosen = response.patients.find(p => String(p.id) === result.value);

                            $('#patient_db_id').val(chosen.id);
                            $('#patient_name').val(chosen.patient_name);
                            $('#display_patient_id').val(chosen.patient_id);
                        }

                        $('#saveAppointmentBtn').click();
                    });

                    return;
                }

                if (response.status === 'confirm_change') {

                    Swal.fire({

                        icon: 'warning',

                        title: 'Slot Already Booked',

                        text: response.message,

                        showCancelButton: true,

                        confirmButtonText: 'Yes, Change Slot',

                        cancelButtonText: 'No',

                        confirmButtonColor: '#405189',

                        cancelButtonColor: '#f06548'

                    }).then((result) => {

                        if (result.isConfirmed) {

                            $('#confirm_slot_change').val(1);

                            $('#saveAppointmentBtn').click();

                        } else {

                            btn.prop('disabled', false);
                        }
                    });

                    return;
                }

                if (response.status) {

                    $('#confirm_slot_change').val('');
                    confirmNewPatient = false;

                    let modalEl =
                        document.getElementById(
                            'appointmentModal'
                        );

                    let modal =
                        bootstrap.Modal.getInstance(
                            modalEl
                        );

                    if (modal) {

                        modal.hide();
                    }

                    let patientName = $('#patient_name').val();

                    let doctorName = $('#doctor_name').val();

                    Swal.fire({

                        icon: 'success',

                        title: 'Appointment Booked Successfully',

                        html:
                            '<div class="text-start">' +

                            '<b>Doctor :</b> ' + doctorName +

                            '<br><br>' +

                            '<b>Patient :</b> ' + patientName +

                            '<br><br>' +

                            '<b>Date :</b> ' + $('#appointment_date').val() +

                            '<br><br>' +

                            '<b>Slot :</b> ' +
                            $('#appointment_time option:selected').text() +

                            '<br><br>' +

                            '<b>Serial Number :</b> ' +
                            (response.token_no ?? '-') +

                            '</div>',

                        confirmButtonColor: '#405189'

                    }).then(() => {

                        window.location.href =
                            '/doctor-appointments';
                    });

                } else {

                    $('#confirm_slot_change').val('');
                    confirmNewPatient = false;

                    btn.prop('disabled', false);

                    Swal.fire({

                        icon: 'error',

                        title: 'Error',

                        text: response.message,

                        confirmButtonColor: '#f06548'
                    });
                }
            },

            error: function (xhr) {

                btn.prop('disabled', false);

                console.log(xhr.responseText);

                Swal.fire({

                    icon: 'error',

                    title: 'Error',

                    text: xhr.responseJSON?.message
                        ?? xhr.responseText
                        ?? 'Something went wrong.',

                    confirmButtonColor: '#f06548'
                });
            }
        });
    });
}
