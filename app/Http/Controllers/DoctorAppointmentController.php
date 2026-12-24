<?php
namespace App\Http\Controllers;

use App\Models\Doctor;
use App\Models\DoctorAppointment;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use App\Models\Specialisation;
use App\Models\Patient;
use App\Services\AppointmentBookingService;
use App\Services\AppointmentReassignmentService;
use App\Services\DoctorScheduleQueryService;
use App\Services\AuditService;

class DoctorAppointmentController extends Controller
{
    private const MODULE_CODE = 'DOCTOR_APPOINTMENT';

    protected $scheduleQuery;
    protected $bookingService;
    protected $reassignmentService;

    public function __construct(
        DoctorScheduleQueryService $scheduleQuery,
        AppointmentBookingService $bookingService,
        AppointmentReassignmentService $reassignmentService
    ) {
        $this->scheduleQuery = $scheduleQuery;
        $this->bookingService = $bookingService;
        $this->reassignmentService = $reassignmentService;
    }
    /**
     * Display a listing of the resource.
     */
    public function index()
    {
        $appointments = DoctorAppointment::with('doctor')
            ->latest()
            ->get();

        $doctors = Doctor::where('status', 1)
            ->where('doctor_name', 'like', 'Dr.%')
            ->get();

        $specialisations = $this->scheduleQuery->getScheduledSpecialisations();

        return view('apps-ecommerce-doctor-appointments', compact(
            'appointments',
            'doctors',
            'specialisations'
        ));
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create()
    {
        //
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        $request->validate([
            'doctor_id' => 'required',
            'doctor_schedule_session_id' => 'required|exists:doctor_schedule_sessions,id',
            'patient_id' => 'nullable|integer|exists:patients,id',
            'patient_name' => 'required',
            'patient_mobile_no' => 'required',
            'patient_age' => 'nullable',
            'patient_age_months' => 'nullable',
            'patient_gender' => 'nullable',
            'appointment_date' => 'required|date',
            'appointment_time' => 'required',
            'remarks' => 'nullable|string',
        ]);

        $result = $this->bookingService->book([
            'doctor_id' => $request->doctor_id,
            'doctor_schedule_session_id' => $request->doctor_schedule_session_id,
            // Real numeric patients.id of an existing patient the operator
            // matched via the mobile-number search, if any -- lets book()
            // correct that same patient's name/age/gender instead of
            // matching by name text (which breaks the moment the name is
            // corrected) or creating a duplicate.
            'patient_id' => $request->patient_id,
            'patient_name' => $request->patient_name,
            'patient_mobile_no' => $request->patient_mobile_no,
            'patient_age' => $request->patient_age,
            'patient_age_months' => $request->patient_age_months,
            'patient_gender' => $request->patient_gender,
            'appointment_date' => $request->appointment_date,
            'appointment_time' => $request->appointment_time,
            'remarks' => $request->remarks,
            'created_by' => Auth::id(),
            'check_similar_patient' => true,
            'confirm_new_patient' => $request->confirm_new_patient,
        ]);

        return response()->json([
            'status' => $result['status'],
            'message' => $result['message'],
            'patients' => $result['patients'] ?? null,
            'token_no' => optional($result['appointment'])->token_no,
        ]);
    }

    /**
     * Display the specified resource.
     */
    public function show(string $id)
    {
        //
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit(string $id)
    {
        //
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, $id, AuditService $auditService)
    {
        $appointment = DoctorAppointment::findOrFail($id);

        $oldData = $appointment->only($appointment->getFillable());

        $appointment->update([
            'appointment_status' => $request->appointment_status,
            'remarks' => $request->remarks,
            'updated_by' => Auth::id()
        ]);

        $auditService->logUpdate(
            self::MODULE_CODE,
            $appointment,
            $oldData,
            $appointment->only($appointment->getFillable()),
            'Appointment updated'
        );

        return response()->json([
            'status' => true,
            'message' => 'Appointment updated successfully.'
        ]);
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy($id, AuditService $auditService)
    {
        $appointment = DoctorAppointment::findOrFail($id);

        $oldData = $appointment->only($appointment->getFillable());

        $appointment->delete();

        $auditService->logDelete(
            self::MODULE_CODE,
            $appointment,
            $oldData,
            'Appointment deleted'
        );

        return response()->json([
            'status' => true,
            'message' => 'Appointment deleted successfully.'
        ]);
    }

    public function getAvailableSlots(Request $request)
    {
        return response()->json(
            $this->scheduleQuery->getAvailableSlots($request->doctor_id, $request->appointment_date)
        );
    }

    /**
     * Tells the booking screen whether the doctor has been marked
     * unavailable on the picked date (a blackout row in
     * doctor_schedule_exceptions), so it can alert the user instead of
     * silently showing an empty slot list. Staff also see the reason.
     */
    public function checkDateAvailability(Request $request)
    {
        $request->validate([
            'doctor_id' => 'required|integer',
            'appointment_date' => 'required|date',
        ]);

        $blackout = $this->scheduleQuery->getBlackout((int) $request->doctor_id, $request->appointment_date);

        return response()->json([
            'unavailable' => (bool) $blackout,
            'reason' => $blackout?->reason,
        ]);
    }

    /**
     * Commits a reviewed batch of appointment reassignments -- see
     * DoctorScheduleExceptionController::store(), which is where the
     * suggestions this batch is built from originally come from (a doctor
     * blackout date that already had Booked appointments on it).
     */
    public function bulkReassign(Request $request)
    {
        $request->validate([
            'doctor_id' => 'required|exists:doctors,id',
            'assignments' => 'required_without:cancellations|array',
            'cancellations' => 'required_without:assignments|array',
            'cancellations.*' => 'integer|exists:doctor_appointments,id',
            'assignments.*.appointment_id' => 'required|integer|exists:doctor_appointments,id',
            'assignments.*.new_date' => 'required|date|after_or_equal:today',
            'assignments.*.new_time' => 'required',
            'assignments.*.new_session_id' => 'required|integer|exists:doctor_schedule_sessions,id',
            'context' => 'nullable|in:blackout,manual',
        ]);

        // 'manual' = staff picked a date's bookings by hand without blocking
        // the date; 'blackout' (default) = opened after marking it unavailable.
        $isManual = $request->input('context') === 'manual';

        $result = $this->reassignmentService->commitReassignments(
            $request->input('assignments', []),
            Auth::id(),
            $isManual ? 'Appointment reassigned manually by staff' : 'Appointment reassigned due to doctor blackout date'
        );
        $notifiedCount = $this->reassignmentService->notifyPatients($result['committed']);

        $cancelResult = $this->reassignmentService->cancelAppointments(
            $request->input('cancellations', []),
            Auth::id(),
            $isManual ? 'Appointment cancelled manually by staff' : 'Appointment cancelled due to doctor blackout date'
        );
        $cancelNotified = $this->reassignmentService->notifyCancelledPatients($cancelResult['committed']);

        $message = count($result['committed']) . ' appointment(s) reassigned, ' . $notifiedCount . ' patient(s) notified via WhatsApp.';

        if (!empty($cancelResult['committed']) || $request->filled('cancellations')) {
            $message .= ' ' . count($cancelResult['committed']) . ' appointment(s) cancelled, ' . $cancelNotified . ' patient(s) notified via WhatsApp.';
        }

        $result['failed'] = array_merge($result['failed'], $cancelResult['failed']);

        if (!empty($result['failed'])) {
            $message .= ' ' . count($result['failed']) . ' could not be processed.';
        }

        return response()->json([
            'status' => true,
            'message' => $message,
            'committed' => $result['committed'],
            'failed' => $result['failed'],
        ]);
    }

    /**
     * Booked appointments for one doctor on one date, each with a suggested
     * next free slot -- feeds the same reassign / cancel review screen used
     * after a blackout, but WITHOUT marking the date unavailable. Read-only.
     */
    public function dateBookings(Request $request)
    {
        $request->validate([
            'doctor_id' => 'required|exists:doctors,id',
            'appointment_date' => 'required|date',
        ]);

        $appointments = DoctorAppointment::where('doctor_id', $request->doctor_id)
            ->whereDate('appointment_date', $request->appointment_date)
            ->where('appointment_status', 'Booked')
            ->orderBy('token_no')
            ->get();

        return response()->json([
            'status' => true,
            'data' => $appointments->isEmpty()
                ? []
                : $this->reassignmentService->suggestReassignments((int) $request->doctor_id, $appointments),
        ]);
    }

    public function getTotalPatients(Request $request)
    {
        $count = DoctorAppointment::where(
            'doctor_id',
            $request->doctor_id
        )
            ->where(
                'appointment_date',
                $request->appointment_date
            )
            ->where('appointment_status', '!=', 'Cancelled')
            ->count();

        // Actual number of (non-cancelled) patients booked -- no token offset.
        return response()->json([
            'total_patients' => $count
        ]);
    }

    public function getDoctorsBySpecialisation(Request $request)
    {
        $doctors = $this->scheduleQuery->getDoctorsBySpecialisation($request->specialisation_id);

        // Per-doctor count of non-cancelled bookings for today and upcoming
        // dates, shown on the staff booking screen's doctor cards. Kept here
        // (not in the shared query service) so the public booking flow does
        // not expose these counts.
        $bookings = DoctorAppointment::query()
            ->selectRaw('doctor_id, DATE(appointment_date) as booking_date, COUNT(*) as total')
            ->whereIn('doctor_id', $doctors->pluck('id'))
            ->whereDate('appointment_date', '>=', now()->toDateString())
            ->where('appointment_status', '!=', 'Cancelled')
            ->groupBy('doctor_id', 'booking_date')
            ->orderBy('booking_date')
            ->get()
            ->groupBy('doctor_id');

        $doctors->each(function ($doctor) use ($bookings) {
            $doctor->booking_counts = ($bookings->get($doctor->id) ?? collect())
                ->map(fn ($row) => [
                    'date' => $row->booking_date,
                    'total' => (int) $row->total,
                ])
                ->values();
        });

        return response()->json($doctors);
    }

    public function getAvailableDays(Request $request)
    {
        return response()->json(
            $this->scheduleQuery->getAvailableDays($request->doctor_id)
        );
    }

    public function getPatientsByMobile(Request $request)
    {
        $patients = Patient::where(
            'mobile_no',
            $request->mobile_no
        )
            ->orderBy('patient_name')
            ->get([
                'id',
                'patient_id',
                'patient_name',
                'age',
                'age_months',
                'age_recorded_on',
                'gender'
            ]);

        return response()->json($patients);
    }
    public function getPatientAppointments(Request $request)
    {
        $appointments = DoctorAppointment::leftJoin(
            'doctors',
            'doctor_appointments.doctor_id',
            '=',
            'doctors.id'
        )

            ->where(
                'doctor_appointments.patient_mobile_no',
                $request->mobile_no
            )

            ->where(
                'doctor_appointments.patient_name',
                $request->patient_name
            )

            ->select(
                'doctor_appointments.*',
                'doctors.doctor_name'
            )

            ->orderBy(
                'doctor_appointments.appointment_date',
                'desc'
            )

            ->get();

        return response()->json($appointments);
    }
    public function getPatientDetails(Request $request)
    {
        $request->validate([
            'patient_id' => 'required|integer',
            'mobile_no' => 'required',
        ]);

        $patient = Patient::where('id', $request->patient_id)
            ->where('mobile_no', $request->mobile_no)
            ->first();

        if ($patient) {
            $patient->exposeAge();
        }

        return response()->json($patient);
    }
}
