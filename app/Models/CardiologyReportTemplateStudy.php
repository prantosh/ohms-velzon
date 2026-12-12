<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CardiologyReportTemplateStudy extends Model
{
    public $timestamps = false;

    protected $fillable = ['template_id', 'item_code_sub'];
}
