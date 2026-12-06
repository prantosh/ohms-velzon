"use strict";

let verificationToken = null;
let verifiedMobile = null;

/*
|--------------------------------------------------------------------------
| STEP NAVIGATION
|--------------------------------------------------------------------------
*/

function showStep(stepId) {
    $('.booking-step').removeClass('active');
    $('#' + stepId).addClass('active');
    $('html, body').animate({ scrollTop: 0 }, 200);
}

/*
|--------------------------------------------------------------------------
| CLOSE
|--------------------------------------------------------------------------
| This page is opened as its own tab via a plain link from the main site
| (not window.open()'d by script), so browsers will normally block
| window.close() here -- it's attempted anyway in case it does work, and
| the fallback sends the patient back to the main website after a short
| delay (which never fires if the close above actually succeeded, since
| the page is gone by then).
*/

function closeBookingPage() {

    window.close();

    setTimeout(function () {
        window.location.href = 'https://abssrk.online';
    }, 150);
}

$(document).on('click', '.closeBookingBtn', function () {
    closeBookingPage();
});

/*
|--------------------------------------------------------------------------
| OTP -- SEND
|--------------------------------------------------------------------------
*/

$(document).on('click', '#sendOtpBtn', function () {

    let mobile = $('#patient_mobile_no').val().trim();

    if (!/^[1-9][0-9]{9}$/.test(mobile)) {
        Swal.fire({ icon: 'warning', title: 'Enter a valid 10 digit mobile number' });
        return;
    }

    let btn = $(this);
    btn.prop('disabled', true).text('Sending...');

    $.ajax({
        url: '/book-appointment/send-otp',
        type: 'POST',
        data: {
            mobile_no: mobile,
            _token: $('meta[name="csrf-token"]').attr('content')
        },
        success: function (response) {

            // Keep the button locked until the current OTP expires (server tells us when).
            let remaining = parseInt(response.retry_after, 10) || 60;

            let alreadySent = !response.status && response.already_sent;

            if (alreadySent) {
                // OTP already delivered earlier: show the entry boxes, lock resend.
                $('#otpEntryRow').show();
                $('#patient_mobile_no').prop('readonly', true);
                Swal.fire({ icon: 'info', title: 'OTP already sent', text: response.message });
            } else if (!response.status) {
                btn.prop('disabled', false).text('Send OTP via WhatsApp');
                Swal.fire({ icon: 'error', title: 'Could not send OTP', text: response.message });
                return;
            }

            btn.prop('disabled', true).text('Resend in ' + remaining + 's');
            let timer = setInterval(function () {
                remaining--;
                if (remaining <= 0) {
                    clearInterval(timer);
                    btn.prop('disabled', false).text('Send OTP via WhatsApp');
                } else {
                    btn.text('Resend in ' + remaining + 's');
                }
            }, 1000);

            if (alreadySent) {
                return;
            }

            $('#otpEntryRow').show();
            $('#patient_mobile_no').prop('readonly', true);
            $('.otp-box').val('');
            $('#otpInputs .otp-box').first().focus();

            Swal.fire({ icon: 'success', title: 'OTP Sent', text: response.message, timer: 2000, showConfirmButton: false });
        },
        error: function () {
            // The OTP may have been delivered even though the request failed
            // (timeout), so make the patient wait before retrying.
            let wait = 30;
            btn.prop('disabled', true).text('Retry in ' + wait + 's');
            let t = setInterval(function () {
                wait--;
                if (wait <= 0) {
                    clearInterval(t);
                    btn.prop('disabled', false).text('Send OTP via WhatsApp');
                } else {
                    btn.text('Retry in ' + wait + 's');
                }
            }, 1000);
            Swal.fire({ icon: 'error', title: 'Something went wrong.', text: 'If a WhatsApp message arrives, use that OTP. Otherwise retry shortly.' });
        }
    });
});

$(document).on('click', '#resendOtpBtn', function () {
    $('#otpEntryRow').hide();
    $('#patient_mobile_no').prop('readonly', false).val('');
    $('.otp-box').val('');
});

/*
|--------------------------------------------------------------------------
| OTP INPUT BOXES -- auto-advance
|--------------------------------------------------------------------------
*/

$(document).on('input', '.otp-box', function () {

    this.value = this.value.replace(/\D/g, '').substring(0, 1);

    if (this.value.length === 1) {
        $(this).next('.otp-box').focus();
    }
});

$(document).on('keydown', '.otp-box', function (e) {

    if (e.key === 'Backspace' && this.value === '') {
        $(this).prev('.otp-box').focus();
    }
});

/*
|--------------------------------------------------------------------------
| OTP -- VERIFY
|--------------------------------------------------------------------------
*/

$(document).on('click', '#verifyOtpBtn', function () {

    let code = '';
    $('.otp-box').each(function () { code += $(this).val(); });

    if (code.length !== 6) {
        Swal.fire({ icon: 'warning', title: 'Enter the complete 6 digit OTP' });
        return;
    }

    let mobile = $('#patient_mobile_no').val().trim();
    let btn = $(this);
    btn.prop('disabled', true).text('Verifying...');

    $.ajax({
        url: '/book-appointment/verify-otp',
        type: 'POST',
        data: {
            mobile_no: mobile,
            otp_code: code,
            _token: $('meta[name="csrf-token"]').attr('content')
        },
        success: function (response) {

            btn.prop('disabled', false).text('Verify OTP');

            if (!response.status) {
                Swal.fire({ icon: 'error', title: 'Verification Failed', text: response.message });
                return;
            }

            verificationToken = response.verification_token;
            verifiedMobile = mobile;

            showStep('step-doctor');
        },
        error: function () {
            btn.prop('disabled', false).text('Verify OTP');
            Swal.fire({ icon: 'error', title: 'Something went wrong. Please try again.' });
        }
    });
});

/*
|--------------------------------------------------------------------------
| SPECIALISATION -> DOCTOR CARDS
|--------------------------------------------------------------------------
*/

$(document).on('change', '#specialisation_id', function () {

    let specialisationId = $(this).val();

    $('#doctorListDiv').html('');

    if (!specialisationId) {
        return;
    }

    $.ajax({
        url: '/book-appointment/doctors-by-specialisation',
        type: 'POST',
        data: {
            specialisation_id: specialisationId,
            _token: $('meta[name="csrf-token"]').attr('content')
        },
        success: function (response) {

            let html = '';

            if (!response.length) {
                html = '<div class="col-12 text-muted text-center py-4">No doctors available for this specialisation right now.</div>';
            }

            // Same card design as the staff booking screen, minus the
            // patients-booked, experience and consultation-fee sections.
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

                html += `
                    <div class="col-xl-4 col-md-6 mb-4">
                        <div class="doc-card h-100">

                            <div class="doc-card-head">
                                <i class="ri-stethoscope-line doc-card-watermark"></i>
                                <h5 class="doc-card-name">${doctor.doctor_name}</h5>
                                <span class="doc-card-spec">
                                    <i class="ri-hospital-line me-1"></i>${doctor.specialisation ? doctor.specialisation.category : ''}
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

                                <button type="button"
                                        class="btn doc-book-btn bookAppointmentBtn w-100 mt-auto"
                                        data-id="${doctor.id}"
                                        data-name="${doctor.doctor_name}">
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
});

// Specialisation buttons: mark the clicked one active and feed its id to the
// hidden #specialisation_id, whose change handler loads the doctor cards.
$(document).on('click', '.spec-btn', function () {
    $('.spec-btn').removeClass('active');
    $(this).addClass('active');
    $('#specialisation_id').val($(this).data('id')).trigger('change');
});

$(document).on('click', '.bookAppointmentBtn', function () {

    let doctorId = $(this).data('id');
    let doctorName = $(this).data('name');

    $('#doctor_id').val(doctorId);
    $('#doctor_name').val(doctorName);

    $('#appointment_date').val('');
    $('#appointment_time').html('<option value="">Select Slot</option>');

    showStep('step-details');
    loadDoctorDays(doctorId);
});

$(document).on('click', '#backToDoctorsBtn', function () {
    showStep('step-doctor');
});

/*
|--------------------------------------------------------------------------
| AVAILABLE DAYS / SLOTS
|--------------------------------------------------------------------------
*/

function loadDoctorDays(doctorId) {

    $.ajax({
        url: '/book-appointment/available-days',
        type: 'POST',
        data: {
            doctor_id: doctorId,
            _token: $('meta[name="csrf-token"]').attr('content')
        },
        success: function (days) {

            let select = $('#appointment_day');
            select.html('<option value="">Select Day</option>');

            days.forEach(function (day) {
                select.append(`<option value="${day}">${day}</option>`);
            });
        }
    });
}

// Guards against an out-of-order AJAX response: if the date is changed
// again before an earlier available-slots request finishes, that earlier
// response could otherwise arrive AFTER the newer one and overwrite the
// dropdown with slots for a date that's no longer selected. Each request
// is tagged with the request-time date and a monotonically increasing
// sequence number; a response is only applied if both still match the
// current state when it arrives.
let slotsRequestSeq = 0;

$(document).on('change', '#appointment_date', function () {

    let doctorId = $('#doctor_id').val();
    let dateStr = $(this).val();

    slotsRequestSeq++;
    let thisRequestSeq = slotsRequestSeq;

    if (!doctorId || !dateStr) {
        $('#appointment_time').html('<option value="">Select Slot</option>');
        return;
    }

    let parts = dateStr.split('-');
    let mysqlDate = parts[2] + '-' + parts[1] + '-' + parts[0];

    // The "Available Day" dropdown is just a reference list of the
    // doctor's working days -- it was never actually cross-checked against
    // the calendar date picked below it, so choosing e.g. "Monday" there
    // and then picking a date that happens to fall on a Wednesday silently
    // showed real Wednesday slots with no warning that the day and date
    // didn't match. Block that mismatch here, same as the internal staff
    // booking screen already does.
    let selectedDay = $('#appointment_day').val();

    if (selectedDay) {

        let dateParts = dateStr.split('-');
        let pickedDate = new Date(dateParts[2], dateParts[1] - 1, dateParts[0]);
        let actualDay = pickedDate.toLocaleDateString('en-US', { weekday: 'long' });

        if (selectedDay.toLowerCase() !== actualDay.toLowerCase()) {

            Swal.fire({
                icon: 'warning',
                title: 'Date does not match selected day',
                text: `${dateStr} is a ${actualDay}, not ${selectedDay}. Please pick a date that falls on ${selectedDay}, or change the "Available Day" selection.`
            });

            $(this).val('');
            $('#appointment_time').html('<option value="">Select Slot</option>');
            return;
        }
    }

    // Clear immediately so a stale slot from a previous date is never
    // left on screen while the new request is in flight.
    $('#appointment_time').html('<option value="">Loading...</option>');

    $.ajax({
        url: '/book-appointment/available-slots',
        type: 'POST',
        data: {
            doctor_id: doctorId,
            appointment_date: mysqlDate,
            _token: $('meta[name="csrf-token"]').attr('content')
        },
        success: function (slots) {

            // A newer date-change (and its own request) has happened
            // since this one fired -- this response is stale, discard it.
            if (thisRequestSeq !== slotsRequestSeq) {
                return;
            }

            // The date field itself has since changed further (defensive
            // double-check alongside the sequence guard above).
            if ($('#appointment_date').val() !== dateStr) {
                return;
            }

            let select = $('#appointment_time');
            select.html('<option value="">Select Slot</option>');

            if (!slots.length) {
                select.append('<option value="" disabled>No slots available on this date</option>');

                // Empty could just mean fully booked -- check whether the
                // doctor was marked unavailable on this date and say so.
                alertIfDoctorUnavailable(doctorId, mysqlDate, dateStr, thisRequestSeq);
                return;
            }

            slots.forEach(function (slot) {
                select.append(`<option value="${slot.value}" data-session-id="${slot.session_id}">${slot.display}</option>`);
            });
        }
    });
});

function alertIfDoctorUnavailable(doctorId, mysqlDate, dateStr, requestSeq) {

    $.ajax({
        url: '/book-appointment/check-date-availability',
        type: 'POST',
        data: {
            doctor_id: doctorId,
            appointment_date: mysqlDate,
            _token: $('meta[name="csrf-token"]').attr('content')
        },
        success: function (response) {

            // Same stale-response guard as the slots request.
            if (requestSeq !== slotsRequestSeq || $('#appointment_date').val() !== dateStr) {
                return;
            }

            if (!response || !response.unavailable) {
                return;
            }

            Swal.fire({
                icon: 'error',
                title: 'Doctor Not Available',
                text: `The doctor is not available on ${dateStr}. Please choose a different date.`
            });

            $('#appointment_date').val('');
            $('#appointment_time').html('<option value="">Select Slot</option>');
        }
    });
}

/*
|--------------------------------------------------------------------------
| SAVE APPOINTMENT
|--------------------------------------------------------------------------
*/

$(document).on('click', '#saveAppointmentBtn', function () {

    let doctorId = $('#doctor_id').val();
    let sessionId = $('#appointment_time option:selected').data('session-id');
    let dateStr = $('#appointment_date').val();
    let timeVal = $('#appointment_time').val();
    let patientName = $('#patient_name').val().trim();
    let patientAge = $('#patient_age').val();
    let patientAgeMonths = $('#patient_age_months').val();
    let patientGender = $('#patient_gender').val();

    if (!doctorId || !dateStr || !timeVal || !sessionId) {
        Swal.fire({ icon: 'warning', title: 'Please select date and slot' });
        return;
    }

    if (!patientName || (String(patientAge).trim() === '' && String(patientAgeMonths).trim() === '') || !patientGender) {
        Swal.fire({ icon: 'warning', title: 'Please fill in patient name, age and gender' });
        return;
    }

    if (!verificationToken || !verifiedMobile) {
        Swal.fire({ icon: 'error', title: 'Mobile number not verified', text: 'Please verify your mobile number again.' });
        showStep('step-mobile');
        return;
    }

    let parts = dateStr.split('-');
    let mysqlDate = parts[2] + '-' + parts[1] + '-' + parts[0];

    let btn = $(this);
    btn.prop('disabled', true).text('Booking...');

    $.ajax({
        url: '/book-appointment/store',
        type: 'POST',
        data: {
            doctor_id: doctorId,
            doctor_schedule_session_id: sessionId,
            patient_name: patientName,
            patient_mobile_no: verifiedMobile,
            patient_age: patientAge,
            patient_age_months: patientAgeMonths,
            patient_gender: patientGender,
            appointment_date: mysqlDate,
            appointment_time: timeVal,
            verification_token: verificationToken,
            _token: $('meta[name="csrf-token"]').attr('content')
        },
        success: function (response) {

            btn.prop('disabled', false).text('Confirm Booking');

            if (!response.status) {
                Swal.fire({ icon: 'error', title: 'Could not book appointment', text: response.message });
                return;
            }

            window.location.href = '/book-appointment/confirmation/' + response.appointment_no;
        },
        error: function () {
            btn.prop('disabled', false).text('Confirm Booking');
            Swal.fire({ icon: 'error', title: 'Something went wrong. Please try again.' });
        }
    });
});

/*
|--------------------------------------------------------------------------
| INIT
|--------------------------------------------------------------------------
*/

$(document).ready(function () {

    flatpickr('#appointment_date', {
        dateFormat: 'd-m-Y',
        minDate: 'today',
        allowInput: false
    });

    $(document).on('input', '#patient_mobile_no', function () {
        this.value = this.value.replace(/\D/g, '').substring(0, 10);
    });
});
