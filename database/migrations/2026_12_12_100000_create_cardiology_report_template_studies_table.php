<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {

    public function up(): void
    {
        // Lets one template serve several Echo studies. No FK (house rule for
        // legacy-engine tables); cardiology_report_templates.item_code_sub is
        // kept as the "primary" (first) study for backward compatibility.
        // Re-runnable: a failed earlier attempt may have left the table behind.
        if (!Schema::hasTable('cardiology_report_template_studies')) {
        Schema::create('cardiology_report_template_studies', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('template_id');
            $table->string('item_code_sub', 30);
            $table->unique(['template_id', 'item_code_sub'], 'crts_template_study_unique');
            $table->index('item_code_sub');
        });
        }

        DB::statement(
            'INSERT INTO cardiology_report_template_studies (template_id, item_code_sub)
             SELECT id, item_code_sub FROM cardiology_report_templates
             WHERE NOT EXISTS (SELECT 1 FROM cardiology_report_template_studies x
                 WHERE x.template_id = cardiology_report_templates.id AND x.item_code_sub = cardiology_report_templates.item_code_sub)'
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('cardiology_report_template_studies');
    }
};
