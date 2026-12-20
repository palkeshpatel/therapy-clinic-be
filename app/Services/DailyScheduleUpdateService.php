<?php

namespace App\Services;

use App\Helpers\ApiResponse;
use App\Models\DailySchedule;
use App\Models\Therapist;
use App\Models\TherapySession;
use App\Models\TimeSlot;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class DailyScheduleUpdateService
{
    /**
     * Validate and apply a status and/or time-slot update to a DailySchedule row.
     */
    public static function applySlotAndStatusUpdate(
        DailySchedule $row,
        ?string $nextStatus,
        ?int $nextSlotId,
        bool $hasAttendance = false,
        ?string $nextAttendance = null
    ) {
        if ($nextStatus === null && $nextSlotId === null && ! $hasAttendance) {
            return ApiResponse::error('No changes supplied', 422);
        }

        $oldSlotId = (int) $row->slot_id;
        $slotChanged = $nextSlotId !== null && $nextSlotId !== $oldSlotId;

        if ($slotChanged) {
            if ($row->status === 'cancelled') {
                return ApiResponse::error('Cancelled booking time cannot be changed', 422);
            }

            $newSlot = TimeSlot::find($nextSlotId);
            if (! $newSlot) {
                return ApiResponse::error('Selected time slot not found', 422);
            }

            $therapist = Therapist::find($row->therapist_id);
            if ($therapist && $therapist->shift_start_time && $therapist->shift_end_time) {
                if (
                    $newSlot->start_time < $therapist->shift_start_time
                    || $newSlot->end_time > $therapist->shift_end_time
                ) {
                    $s = Carbon::parse($therapist->shift_start_time)->format('g:i A');
                    $e = Carbon::parse($therapist->shift_end_time)->format('g:i A');
                    return ApiResponse::error(
                        "Therapist {$therapist->name} is not available during the selected shift time. Available shift: {$s} to {$e} only.",
                        422
                    );
                }
            }

            $date = Carbon::parse($row->date)->toDateString();
            $otherBookings = DailySchedule::query()
                ->with(['slot', 'therapist', 'patient'])
                ->whereDate('date', $date)
                ->where('patient_id', $row->patient_id)
                ->where('id', '!=', $row->id)
                ->where('status', '!=', 'cancelled')
                ->get();

            foreach ($otherBookings as $other) {
                if ((int) $other->therapist_id === (int) $row->therapist_id && (int) $other->slot_id === $nextSlotId) {
                    $patientName = $other->patient?->patient_name ?? 'This patient';
                    return ApiResponse::error("{$patientName} is already booked in this time slot.", 409);
                }

                $otherSlot = $other->slot;
                if (
                    $otherSlot
                    && $newSlot->start_time < $otherSlot->end_time
                    && $newSlot->end_time > $otherSlot->start_time
                ) {
                    $patientName = $other->patient?->patient_name ?? 'This patient';
                    $s = Carbon::parse($otherSlot->start_time)->format('g:i A');
                    $e = Carbon::parse($otherSlot->end_time)->format('g:i A');
                    $with = $other->therapist ? " with {$other->therapist->name}" : '';
                    return ApiResponse::error(
                        "{$patientName} already has another session ({$s} – {$e}{$with}) at that time.",
                        422
                    );
                }
            }
        }

        if ($nextStatus !== null) {
            if ($nextStatus === 'in_progress') {
                if ($row->status !== 'scheduled') {
                    return ApiResponse::error('Only scheduled bookings can be started', 422);
                }
                if (! Carbon::parse($row->date)->isToday()) {
                    return ApiResponse::error("You can only start today's sessions", 422);
                }
            }
            if ($nextStatus === 'completed' && ! in_array($row->status, ['scheduled', 'in_progress', 'completed'], true)) {
                return ApiResponse::error('Invalid status transition', 422);
            }
            if (
                $nextStatus === 'force_completed'
                && ! in_array($row->status, ['scheduled', 'in_progress', 'completed', 'force_completed'], true)
            ) {
                return ApiResponse::error('Invalid status transition', 422);
            }
        }

        DB::transaction(function () use ($row, $nextStatus, $nextSlotId, $oldSlotId, $slotChanged, $hasAttendance, $nextAttendance) {
            if ($slotChanged) {
                $date = Carbon::parse($row->date)->toDateString();

                // Clean up any stale cancelled row that shares the target unique key.
                DailySchedule::query()
                    ->whereDate('date', $date)
                    ->where('slot_id', $nextSlotId)
                    ->where('therapist_id', $row->therapist_id)
                    ->where('patient_id', $row->patient_id)
                    ->where('id', '!=', $row->id)
                    ->where('status', 'cancelled')
                    ->delete();

                $row->slot_id = $nextSlotId;

                TherapySession::query()
                    ->where('patient_id', $row->patient_id)
                    ->where('therapist_id', $row->therapist_id)
                    ->where('slot_id', $oldSlotId)
                    ->whereDate('session_date', $date)
                    ->update(['slot_id' => $nextSlotId]);
            }

            if ($nextStatus !== null) {
                $row->status = $nextStatus;
            }

            if ($hasAttendance) {
                $row->patient_attendance = $nextAttendance;
            }

            $row->save();
        });

        $row->load(['slot', 'patient', 'therapist', 'therapy']);

        return ApiResponse::success($row, 'Updated');
    }
}
