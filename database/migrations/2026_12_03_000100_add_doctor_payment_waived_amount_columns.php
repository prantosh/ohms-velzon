<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
| Partial doctor-payment waiver.
|
| invoice_details.doctor_payment_waived_amount = how much of the doctor's
| scheduled fee (payment_value) the doctor gave up. The existing boolean
| doctor_payment_waived stays and now means "the WHOLE fee is waived"
| (waived_amount = payment_value), so every existing reader keeps working.
| doctor_payables.waived_amount mirrors it for settlement audit;
| payable_amount there remains the net actually owed to the doctor.
|
| No foreign keys (invoice_details is MyISAM).
*/
return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasColumn('invoice_details', 'doctor_payment_waived_amount')) {
            Schema::table('invoice_details', function (Blueprint $table) {
                $table->decimal('doctor_payment_waived_amount', 10, 2)->default(0);
            });
        }

        if (!Schema::hasColumn('doctor_payables', 'waived_amount')) {
            Schema::table('doctor_payables', function (Blueprint $table) {
                $table->decimal('waived_amount', 10, 2)->default(0);
            });
        }

        // Existing full waivers: waived amount == the scheduled fee.
        DB::table('invoice_details')
            ->where('doctor_payment_waived', true)
            ->where('doctor_payment_waived_amount', 0)
            ->update(['doctor_payment_waived_amount' => DB::raw('payment_value')]);
    }

    public function down(): void
    {
        if (Schema::hasColumn('invoice_details', 'doctor_payment_waived_amount')) {
            Schema::table('invoice_details', function (Blueprint $table) {
                $table->dropColumn('doctor_payment_waived_amount');
            });
        }

        if (Schema::hasColumn('doctor_payables', 'waived_amount')) {
            Schema::table('doctor_payables', function (Blueprint $table) {
                $table->dropColumn('waived_amount');
            });
        }
    }
};
