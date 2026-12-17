<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Inquiry extends Model
{
    use SoftDeletes;

    protected $table = 'inquiries';

    protected $fillable = [
        'patient_name',
        'guardian_name',
        'phone',
        'email',
        'dob',
        'joining_date',
        'gender',
        'address',
        'notes',
        'status',
        'referred_by',
        'referral_percentage',
        'schedule_type',
        'selected_days',
        'converted_patient_id',
        'created_by',
    ];

    protected $casts = [
        'dob' => 'date',
        'joining_date' => 'date',
        'selected_days' => 'array',
        'referral_percentage' => 'float',
    ];

    public function convertedPatient()
    {
        return $this->belongsTo(Patient::class, 'converted_patient_id');
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
