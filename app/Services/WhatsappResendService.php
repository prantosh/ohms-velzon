<?php

namespace App\Services;

use App\Http\Controllers\AmbulanceRentalController;
use App\Http\Controllers\CardiologyReportController;
use App\Http\Controllers\DiagnosticInvoiceController;
use App\Http\Controllers\DoctorVisitInvoiceController;
use App\Http\Controllers\EquipmentRentalController;
use App\Http\Controllers\MembershipFeeController;
use App\Http\Controllers\NonPathologyReportController;
use App\Http\Controllers\PathologyReportController;
use App\Http\Controllers\TestResultEntryController;
use App\Http\Controllers\UsgReportController;
use App\Http\Controllers\XrayReportUploadController;
use App\Models\CardiologyReportFinding;
use App\Models\Doctor;
use App\Models\DoctorAppointment;
use App\Models\Invoice;
use App\Models\NonPathologyReportFinding;
use App\Models\UsgReportFinding;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Resend for the WhatsApp Message Report.
 *
 * whatsapp_message_logs keeps no message content, so a message cannot be
 * replayed from its log row. Instead each type is sent again through the
 * SAME code path its own screen uses for a manual send (so confirmation,
 * due-payment and auto-send gates all still apply), keyed by the invoice /
 * appointment number on the log row.
 *
 * The outcome is read from the NEW whatsapp_message_logs row that send
 * writes, not from the controller's JSON shape (which differs per module).
 */
class WhatsappResendService
{
    // Types that can be resent, and why the others cannot.
    private const SUPPORTED = [
        'APPOINTMENT', 'DOCTOR_APPOINTMENT_CANCELLED', 'APPT_CANCELLED_ON_REQUEST',
        'INVOICE', 'DOCTOR_VISIT_INVOICE',
        'TEST_REPORT', 'PATHOLOGY_REPORT', 'XRAY_REPORT',
        'USG_REPORT', 'CARDIOLOGY_REPORT', 'NON_PATHOLOGY_REPORT',
    ];

    private const UNSUPPORTED_REASONS = [
        'DOCTOR_APPOINTMENT_REASSIGNED' => 'Cannot be resent: the old appointment date/time it mentions is not stored.',
        'DOCTOR_SCHEDULE_CHANGE' => 'Cannot be resent: the old schedule it mentions is not stored.',
        'OTP_APPOINTMENT_BOOKING' => 'OTP messages are never resent.',
        'OTP_FORGOT_PASSWORD' => 'OTP messages are never resent.',
        'OTP' => 'OTP messages are never resent.',
    ];

    /**
     * Whether the Resend button should be offered for a log row.
     *
     * @return array{can: bool, note: ?string}
     */
    public function eligibility(object $row): array
    {
        $failed = $row->status === 'FAILED';
        $notDelivered = $row->status === 'SENT' && ($row->delivery_status ?? null) === 'FAILED';

        if (!$failed && !$notDelivered) {
            return ['can' => false, 'note' => null];
        }

        if (!empty($row->resent_at)) {
            return ['can' => false, 'note' => null];
        }

        if (!in_array($row->message_type, self::SUPPORTED, true)) {
            return ['can' => false, 'note' => self::UNSUPPORTED_REASONS[$row->message_type] ?? 'Resend is not available for this message type.'];
        }

        // Someone already retried it from the invoice/report screen and it worked.
        $later = DB::table('whatsapp_message_logs')
            ->where('invoice_no', $row->invoice_no)
            ->where('message_type', $row->message_type)
            ->where('id', '>', $row->id)
            ->where('status', 'SENT')
            ->where(fn ($q) => $q->whereNull('delivery_status')->orWhere('delivery_status', '!=', 'FAILED'))
            ->orderByDesc('id')
            ->first(['created_at']);

        if ($later) {
            return ['can' => false, 'note' => 'Already sent successfully on ' . Carbon::parse($later->created_at)->format('d-m-Y h:i A') . '.'];
        }

        return ['can' => true, 'note' => null];
    }

    /** @return array{ok: bool, message: string} */
    public function resend(object $row): array
    {
        $beforeId = (int) DB::table('whatsapp_message_logs')->max('id');

        try {
            $json = $this->dispatch($row);
        } catch (\Throwable $e) {
            Log::error('WhatsApp resend failed: ' . $e->getMessage(), ['log_id' => $row->id, 'type' => $row->message_type, 'file' => $e->getFile() . ':' . $e->getLine()]);

            return ['ok' => false, 'message' => 'Resend failed: ' . $e->getMessage()];
        }

        $new = DB::table('whatsapp_message_logs')
            ->where('id', '>', $beforeId)
            ->where('invoice_no', $row->invoice_no)
            ->where('message_type', $row->message_type)
            ->orderByDesc('id')
            ->first(['status', 'response']);

        if ($new) {
            return match ($new->status) {
                'SENT' => ['ok' => true, 'message' => 'Message sent again.'],
                'SKIPPED' => ['ok' => false, 'message' => 'Not sent: WhatsApp auto-send for this message type is switched off in the Auto-Send settings.'],
                default => ['ok' => false, 'message' => 'WATI rejected it again: ' . \Illuminate\Support\Str::limit((string) $new->response, 200)],
            };
        }

        // The module refused before logging anything (report not confirmed,
        // payment due, invoice cancelled ...): pass its reason on.
        $okFlag = ($json['success'] ?? $json['status'] ?? false) === true;

        return ['ok' => $okFlag, 'message' => (string) ($json['message'] ?? ($okFlag ? 'Message sent again.' : 'Could not resend this message.'))];
    }

    /* ------------------------------------------------------------------ */

    private function dispatch(object $row): array
    {
        $no = (string) $row->invoice_no;

        switch ($row->message_type) {

            case 'APPOINTMENT':
            case 'DOCTOR_APPOINTMENT_CANCELLED':
            case 'APPT_CANCELLED_ON_REQUEST':
                return $this->resendAppointmentMessage($row->message_type, $no);

            case 'INVOICE':
                $invoice = $this->invoice($no);
                $class = match ($invoice->invoice_type) {
                    'DIAGNOSTIC' => DiagnosticInvoiceController::class,
                    'OXYGEN_RENT', 'CONCENTRATOR_RENT' => EquipmentRentalController::class,
                    'AMBULANCE_RENT' => AmbulanceRentalController::class,
                    'MEMBERSHIP_FEE' => MembershipFeeController::class,
                    default => null,
                };

                return $class ? $this->call($class, 'sendWhatsapp', ['id' => $invoice->id]) : $this->refuse('Unknown invoice type.');

            case 'DOCTOR_VISIT_INVOICE':
                return $this->call(DoctorVisitInvoiceController::class, 'sendWhatsapp', ['id' => $this->invoice($no)->id]);

            case 'TEST_REPORT':
                return $this->call(TestResultEntryController::class, 'sendWhatsapp', ['id' => $this->invoice($no)->id]);

            case 'XRAY_REPORT':
                return $this->call(XrayReportUploadController::class, 'sendWhatsappNow', ['invoiceId' => $this->invoice($no)->id]);

            case 'PATHOLOGY_REPORT':
                return $this->call(PathologyReportController::class, 'sendWhatsapp', [
                    'request' => Request::create('/', 'POST', ['invoice_no' => $no]),
                ]);

            case 'USG_REPORT':
                return $this->findingResend(UsgReportFinding::class, UsgReportController::class, $no);

            case 'CARDIOLOGY_REPORT':
                return $this->findingResend(CardiologyReportFinding::class, CardiologyReportController::class, $no);

            case 'NON_PATHOLOGY_REPORT':
                return $this->findingResend(NonPathologyReportFinding::class, NonPathologyReportController::class, $no);
        }

        return $this->refuse('Resend is not available for this message type.');
    }

    private function resendAppointmentMessage(string $type, string $appointmentNo): array
    {
        $appt = DoctorAppointment::where('appointment_no', $appointmentNo)->first();

        if (!$appt) {
            return $this->refuse("Appointment {$appointmentNo} was not found.");
        }

        if (Carbon::parse($appt->appointment_date)->lt(Carbon::today())) {
            return $this->refuse('That appointment date has already passed, so the message is no longer useful.');
        }

        $doctor = Doctor::find($appt->doctor_id);

        if (!$doctor) {
            return $this->refuse('The doctor on this appointment no longer exists.');
        }

        if ($type === 'APPOINTMENT') {
            if ($appt->appointment_status !== 'Booked') {
                return $this->refuse('This appointment is no longer booked (' . $appt->appointment_status . ').');
            }

            app(AppointmentBookingService::class)->resendConfirmation($appt);

            return ['status' => true];
        }

        if ($appt->appointment_status !== 'Cancelled') {
            return $this->refuse('This appointment is not cancelled, so a cancellation notice would be wrong.');
        }

        app(AppointmentReassignmentService::class)->notifyCancelledPatients([[
            'doctor_id' => $appt->doctor_id,
            'appointment_no' => $appt->appointment_no,
            'patient_mobile_no' => $appt->patient_mobile_no,
            'patient_name' => $appt->patient_name,
            'old_date' => $appt->appointment_date,
            'old_time' => Carbon::parse($appt->appointment_time)->format('h:i A'),
        ]], $type === AppointmentReassignmentService::TYPE_CANCELLED_ON_REQUEST);

        return ['status' => true];
    }

    /** USG / Cardiology / Non-pathology: one finding per invoice, else the staff screen must pick. */
    private function findingResend(string $model, string $controller, string $invoiceNo): array
    {
        $findings = $model::where('invoice_no', $invoiceNo)->get();

        if ($findings->count() !== 1) {
            return $this->refuse($findings->isEmpty()
                ? 'No report was found for this invoice.'
                : 'This invoice has several reports - resend from the report screen so the right one is sent.');
        }

        return $this->call($controller, 'sendWhatsapp', ['id' => $findings->first()->id]);
    }

    private function invoice(string $invoiceNo): Invoice
    {
        return Invoice::where('invoice_no', $invoiceNo)->firstOrFail();
    }

    private function call(string $controller, string $method, array $params): array
    {
        $response = app()->call([app($controller), $method], $params);

        return $response instanceof JsonResponse ? (array) $response->getData(true) : ['status' => false, 'message' => 'Unexpected response from ' . class_basename($controller) . '.'];
    }

    private function refuse(string $message): array
    {
        return ['status' => false, 'message' => $message];
    }
}
