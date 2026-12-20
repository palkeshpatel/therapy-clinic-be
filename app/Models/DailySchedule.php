<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DailySchedule extends Model
{
    protected $table = 'daily_schedule';

    protected $fillable = [
        'date',
        'slot_id',
        'patient_id',
        'therapist_id',
        'therapy_id',
        'status',
        'patient_attendance',
        'created_by',
    ];

    protected $casts = [
        'date' => 'date',
        'slot_id' => 'integer',
        'patient_id' => 'integer',
        'therapist_id' => 'integer',
        'therapy_id' => 'integer',
        'created_by' => 'integer',
    ];

    public function slot()
    {
        return $this->belongsTo(TimeSlot::class, 'slot_id');
    }

    public function patient()
    {
        return $this->belongsTo(Patient::class);
    }

    public function therapist()
    {
        return $this->belongsTo(Therapist::class);
    }

    public function therapy()
    {
        return $this->belongsTo(Therapy::class);
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * Exclude scheduled rows whose patient is inactive/on hold so their slot
     * becomes available for other patients without deleting future bookings.
     */
    public function scopeWithoutInactiveScheduled($query)
    {
        return $query->where(function ($q) {
            $q->where('daily_schedule.status', '!=', 'scheduled')
                ->orWhereHas('patient', fn ($pq) => $pq->where('status', 'active'));
        });
    }

    /**
     * Bookings that currently occupy a therapist time slot.
     */
    public function scopeOccupyingSlot($query)
    {
        return $query->where(function ($q) {
            $q->whereIn('daily_schedule.status', ['in_progress', 'completed', 'force_completed'])
                ->orWhere(function ($q2) {
                    $q2->where('daily_schedule.status', 'scheduled')
                        ->whereHas('patient', fn ($pq) => $pq->where('status', 'active'));
                });
        });
    }
}

