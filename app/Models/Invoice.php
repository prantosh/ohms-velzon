<?php
namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Invoice extends Model
{
    protected $fillable = [

        'invoice_no',
        'invoice_type',   // ADD THIS
        'invoice_category',
        'reference_no',
        'appointment_id',
        'appointment_no',
        'doctor_id',

        'patient_id',
        'patient_name',
        'patient_mobile_no',
        'patient_age',
        'patient_gender',

        'invoice_date',

        'consultation_fee',

        'total_amount',
        'discount',
        'paid_amount',
        'due_amount',

        'payment_mode',
        'payment_mode_initial',
        'payment_mode_1',
        'payment_mode_2',
        'received_by',

        'remarks',
        'status',

        'is_card_holder',
        'card_number',

        'item_code',
        'item_code_sub',

        'created_by',
        'updated_by',

        'cancelled',
        'cancelled_by',
        'cancelled_at',
        'cancellation_approved_by',
        'cancellation_remarks',

        'fee_waived',
        'waived_amount',
        'waived_by',
        'waived_at',
        'waiver_approved_by_doctor_id',
        'waiver_reason',

        'payment_failed_reason',
        'payment_failed_by',
        'payment_failed_at',

        'refund_amount',
        'refund_date',
        'paid_amount_1',
        'paid_date_1',

        'paid_amount_2',
        'paid_date_2',
        'doctor_payment_amount',
        'doctor_amount_collected_by',
        'test_date',
        'referred_doctor',
        'payment_edit_count',

        'whatsapp_sent_at',
        'whatsapp_status',
        'whatsapp_send_count',
        'whatsapp_message_id',
        'whatsapp_error',

        'report_delivered_at',
        'report_delivered_by',

        'outsourced_report_received_at',
        'outsourced_report_received_by',
        'outsourced_report_delivered_at',
        'outsourced_report_delivered_by',

        'low_advance_reason',

        'parent_invoice_no',
        'superseded_by_invoice_no',
        'is_modified_invoice',
    ];

    /**
     * Atomically marks this invoice cancelled. Returns false if another
     * request already did. invoices is MyISAM (no transactions or row
     * locks), so this single conditional UPDATE is the only guard against
     * simultaneous requests refunding the same invoice twice. Call it
     * after every validation and before any money is recorded.
     */
    public function claimCancellation(): bool
    {
        return static::query()
            ->whereKey($this->getKey())
            ->where(fn ($q) => $q->whereNull('cancelled')->orWhere('cancelled', '!=', 'Y'))
            ->update(['cancelled' => 'Y']) === 1;
    }

    /** Same guard as claimCancellation(), for returning a rental. */
    public function claimReturn(): bool
    {
        return static::query()
            ->whereKey($this->getKey())
            ->where('status', 'Issued')
            ->update(['status' => 'Returned']) === 1;
    }

    /** Same guard as claimCancellation(), for waiving a doctor visit fee. */
    public function claimFeeWaiver(): bool
    {
        return static::query()
            ->whereKey($this->getKey())
            ->where(fn ($q) => $q->whereNull('cancelled')->orWhere('cancelled', '!=', 'Y'))
            ->where(fn ($q) => $q->whereNull('fee_waived')->orWhere('fee_waived', false))
            ->update(['fee_waived' => true]) === 1;
    }
}
