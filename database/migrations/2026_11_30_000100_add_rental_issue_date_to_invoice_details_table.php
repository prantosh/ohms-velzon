<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    // Date the equipment physically left with the patient (may be earlier
    // than invoice_date). Rent is counted from this date; NULL on older
    // rentals means "fall back to invoice_date".
    public function up(): void
    {
        Schema::table('invoice_details', function (Blueprint $table) {
            $table->date('rental_issue_date')->nullable()->after('equipment_category_id');
        });
    }

    public function down(): void
    {
        Schema::table('invoice_details', function (Blueprint $table) {
            $table->dropColumn('rental_issue_date');
        });
    }
};
