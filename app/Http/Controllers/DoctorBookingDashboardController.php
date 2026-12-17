<?php

namespace App\Http\Controllers;

use App\Models\DoctorAppointment;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class DoctorBookingDashboardController extends Controller
{
    /**
     * Doctors with the dates on which they have booked patients, split into
     * Upcoming (today onwards) and Past (last 3 months). Cancelled
     * appointments are not counted.
     */
    public function index()
    {
        $today = Carbon::today();
        $pastFrom = $today->copy()->subMonths(3);

        $upcoming = $this->group(
            $this->rows($today->toDateString(), null),
            'asc'
        );

        $past = $this->group(
            $this->rows($pastFrom->toDateString(), $today->copy()->subDay()->toDateString()),
            'desc'
        );

        return view('apps-doctor-booking-dashboard', [
            'upcoming' => $upcoming,
            'past' => $past,
            'today' => $today,
            'pastFrom' => $pastFrom,
        ]);
    }

    private function rows(string $from, ?string $to)
    {
        $q = DoctorAppointment::join('doctors', 'doctors.id', '=', 'doctor_appointments.doctor_id')
            ->where('doctor_appointments.appointment_status', '!=', 'Cancelled')
            ->whereDate('doctor_appointments.appointment_date', '>=', $from);

        if ($to) {
            $q->whereDate('doctor_appointments.appointment_date', '<=', $to);
        }

        return $q->groupBy(
                'doctors.id', 'doctors.doctor_code', 'doctors.doctor_name',
                'doctors.specialisation', 'doctors.qualification',
                'doctors.mobile_no', 'doctors.consultation_fee_total',
                'doctors.status', 'doctor_appointments.appointment_date'
            )
            ->select(
                'doctors.id as doctor_id',
                'doctors.doctor_code',
                'doctors.doctor_name',
                'doctors.specialisation',
                'doctors.qualification',
                'doctors.mobile_no',
                'doctors.consultation_fee_total',
                'doctors.status as doctor_status',
                DB::raw('DATE(doctor_appointments.appointment_date) as appt_date'),
                DB::raw('COUNT(*) as patients')
            )
            ->get();
    }

    /** Group per-doctor-per-date rows into one entry per doctor. */
    private function group($rows, string $dateOrder)
    {
        return $rows->groupBy('doctor_id')->map(function ($g) use ($dateOrder) {
            $first = $g->first();
            $dates = $dateOrder === 'asc'
                ? $g->sortBy('appt_date')
                : $g->sortByDesc('appt_date');

            return (object) [
                'doctor' => $first,
                'dates' => $dates->values(),
                'total' => $g->sum('patients'),
            ];
        })->sortBy(fn ($d) => $d->doctor->doctor_name)->values();
    }
}
