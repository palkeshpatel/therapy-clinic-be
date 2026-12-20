<?php

namespace App\Http\Controllers\Api\V1;

use App\Helpers\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\DailySchedule;
use App\Models\Patient;
use App\Models\Therapist;
use App\Models\TherapistSchedule;
use App\Models\TherapySession;
use App\Models\TimeSlot;
use App\Services\DailyScheduleUpdateService;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class SchedulingController extends Controller
{
    public function patientBookings(Request $request, $patientId)
    {
        $date = $request->input('date');

        $query = DailySchedule::query()
            ->with(['slot', 'therapist', 'therapy'])
            ->where('patient_id', $patientId);

        if ($date) {
            $query->whereDate('date', $date);
        }

        $query->orderBy('date')->orderBy('slot_id');

        return ApiResponse::success($query->get(), 'OK');
    }

    public function therapistBookings(Request $request, $therapistId)
    {
        $date = $request->input('date');

        $query = DailySchedule::query()
            ->with(['slot', 'patient', 'therapy', 'therapist'])
            ->withoutInactiveScheduled()
            ->where('therapist_id', $therapistId);

        if ($date) {
            $query->whereDate('date', $date);
        }

        $query->orderBy('date')->orderBy('slot_id');

        return ApiResponse::success($query->get(), 'OK');
    }

    public function takeover(Request $request)
    {
        try {
            $this->validate($request, [
                'booking_id' => ['required', 'integer', 'exists:daily_schedule,id'],
                'new_therapist_id' => ['required', 'integer', 'exists:therapists,id'],
            ]);

            $booking = DailySchedule::findOrFail($request->input('booking_id'));
            
            // Reassign the booking
            $booking->therapist_id = $request->input('new_therapist_id');
            $booking->save();

            return ApiResponse::success($booking, 'Booking reassigned successfully');
        } catch (ValidationException $e) {
            return ApiResponse::error('Validation failed', 422, $e->errors());
        } catch (\Exception $e) {
            return ApiResponse::error('Failed to reassign booking', 500);
        }
    }

    public function daily(Request $request)
    {
        $date = (string) $request->input('date', Carbon::today()->toDateString());

        $query = DailySchedule::query()
            ->with(['slot', 'patient', 'therapist', 'therapy'])
            ->withoutInactiveScheduled();
        $query->whereDate('date', $date)->orderBy('slot_id');
        $myTherapistId = $this->myTherapistIdIfTherapist();

        if ($myTherapistId) {
            $query->where('therapist_id', $myTherapistId);
        } elseif ($therapistId = $request->input('therapist_id')) {
            $query->where('therapist_id', $therapistId);
        }

        $rows = $query->get();

        return ApiResponse::success($this->attachSessionTimes($rows, $date), 'OK');
    }

    public function book(Request $request)
    {
        try {
            $this->validate($request, [
                'date' => ['required', 'date'],
                'slot_id' => ['required', 'integer', 'exists:time_slots,id'],
                'patient_ids' => ['required', 'array', 'min:1'],
                'patient_ids.*' => ['integer', 'exists:patients,id'],
                'therapist_id' => ['required', 'integer', 'exists:therapists,id'],
                'therapy_id' => ['nullable', 'integer', 'exists:therapies,id'],
            ]);

            $date = $request->input('date');
            $slot_id = (int) $request->input('slot_id');
            $therapist_id = (int) $request->input('therapist_id');
            $therapy_id = $request->input('therapy_id');
            $patient_ids = $request->input('patient_ids');

            $createdRows = [];

            $user = $request->user();
            if ($user->role->role_type === 'therapist') {
                $myTherapistId = \App\Models\Therapist::query()->where('user_id', $user->id)->value('id');
                if (! $myTherapistId || $therapist_id !== (int) $myTherapistId) {
                    return ApiResponse::error('Forbidden', 403);
                }
            }

            // Shift Validation
            $slot = \App\Models\TimeSlot::find($slot_id);
            $therapist = \App\Models\Therapist::find($therapist_id);
            
            if ($slot && $therapist && $therapist->shift_start_time && $therapist->shift_end_time) {
                if ($slot->start_time < $therapist->shift_start_time || $slot->end_time > $therapist->shift_end_time) {
                    $s = \Carbon\Carbon::parse($therapist->shift_start_time)->format('g:i A');
                    $e = \Carbon\Carbon::parse($therapist->shift_end_time)->format('g:i A');
                    return ApiResponse::error("Therapist {$therapist->name} is not available during the selected shift time. Available shift: {$s} to {$e} only.", 422);
                }
            }

            $inactivePatient = Patient::query()
                ->whereIn('id', $patient_ids)
                ->where('status', '!=', 'active')
                ->first();
            if ($inactivePatient) {
                return ApiResponse::error("Patient {$inactivePatient->patient_name} is {$inactivePatient->status} and cannot be booked.", 422);
            }

            \DB::beginTransaction();
            foreach ($patient_ids as $patient_id) {
                // Check if this exact booking already exists to prevent duplicate
                $existing = DailySchedule::where([
                    'date' => $date,
                    'slot_id' => $slot_id,
                    'therapist_id' => $therapist_id,
                    'patient_id' => $patient_id,
                ])->first();

                if ($existing) {
                    if ($existing->status === 'cancelled') {
                        $existing->status = 'scheduled';
                        $existing->therapy_id = $therapy_id;
                        $existing->save();
                        $existing->load(['slot', 'patient', 'therapist', 'therapy']);
                        $createdRows[] = $existing;
                    }
                } else {
                    $row = DailySchedule::create([
                        'date' => $date,
                        'slot_id' => $slot_id,
                        'patient_id' => (int) $patient_id,
                        'therapist_id' => $therapist_id,
                        'therapy_id' => $therapy_id,
                        'status' => 'scheduled',
                        'created_by' => Auth::id(),
                    ]);
                    $row->load(['slot', 'patient', 'therapist', 'therapy']);
                    $createdRows[] = $row;
                }
            }
            \DB::commit();

            if (empty($createdRows)) {
                return ApiResponse::error('All selected patients are already booked for this slot', 409);
            }

            return ApiResponse::success($createdRows, 'Booked successfully', 201);
        } catch (ValidationException $e) {
            return ApiResponse::error('Validation failed', 422, $e->errors());
        } catch (\Throwable $e) {
            \DB::rollBack();
            return ApiResponse::error('Booking failed: ' . $e->getMessage(), 500);
        }
    }

    public function update(Request $request, $id)
    {
        $row = DailySchedule::find($id);
        if (! $row) {
            return ApiResponse::error('Booking not found', 404);
        }

        try {
            $user = Auth::user();
            $user?->loadMissing('role');
            $roleType = $user?->role?->role_type;

            // Therapist: only own rows, only status and/or slot_id
            if ($roleType === 'therapist') {
                $myTherapistId = Therapist::query()->where('user_id', $user->id)->value('id');
                if (! $myTherapistId || (int) $row->therapist_id !== (int) $myTherapistId) {
                    return ApiResponse::error('Forbidden', 403);
                }

                $this->validate($request, [
                    'status' => ['sometimes', 'required', Rule::in(['in_progress', 'completed', 'force_completed'])],
                    'slot_id' => ['sometimes', 'required', 'integer', 'exists:time_slots,id'],
                    'patient_attendance' => ['sometimes', 'nullable', Rule::in(['present', 'absent'])],
                ]);

                $nextStatus = $request->has('status') ? (string) $request->input('status') : null;
                $nextSlotId = $request->has('slot_id') ? (int) $request->input('slot_id') : null;
                $hasAttendance = array_key_exists('patient_attendance', $request->all());
                $nextAttendance = $hasAttendance ? $request->input('patient_attendance') : null;

                return DailyScheduleUpdateService::applySlotAndStatusUpdate(
                    $row,
                    $nextStatus,
                    $nextSlotId,
                    $hasAttendance,
                    $nextAttendance
                );
            }

            $this->validate($request, [
                'date' => ['sometimes', 'required', 'date'],
                'slot_id' => ['sometimes', 'required', 'integer', 'exists:time_slots,id'],
                'patient_id' => ['sometimes', 'required', 'integer', 'exists:patients,id'],
                'therapist_id' => ['sometimes', 'required', 'integer', 'exists:therapists,id'],
                'therapy_id' => ['sometimes', 'nullable', 'integer', 'exists:therapies,id'],
                'status' => ['sometimes', 'required', Rule::in(['scheduled', 'in_progress', 'completed', 'cancelled', 'force_completed'])],
                'patient_attendance' => ['sometimes', 'nullable', Rule::in(['present', 'absent'])],
            ]);

            if (
                $request->has('slot_id')
                && ! $request->hasAny(['date', 'patient_id', 'therapist_id', 'therapy_id', 'patient_attendance'])
            ) {
                $nextStatus = $request->has('status') ? (string) $request->input('status') : null;
                return DailyScheduleUpdateService::applySlotAndStatusUpdate(
                    $row,
                    $nextStatus,
                    (int) $request->input('slot_id')
                );
            }

            $oldSlotId = (int) $row->slot_id;
            $oldDate = Carbon::parse($row->date)->toDateString();
            $oldPatientId = (int) $row->patient_id;
            $oldTherapistId = (int) $row->therapist_id;

            $row->fill($request->only(['date', 'slot_id', 'patient_id', 'therapist_id', 'therapy_id', 'status', 'patient_attendance']));
            $row->save();
            if ((int) $row->slot_id !== $oldSlotId) {
                TherapySession::query()
                    ->where('patient_id', $oldPatientId)
                    ->where('therapist_id', $oldTherapistId)
                    ->where('slot_id', $oldSlotId)
                    ->whereDate('session_date', $oldDate)
                    ->update(['slot_id' => (int) $row->slot_id]);
            }
            $row->load(['slot', 'patient', 'therapist', 'therapy']);

            return ApiResponse::success($row, 'Updated');
        } catch (ValidationException $e) {
            return ApiResponse::error('Validation failed', 422, $e->errors());
        } catch (\Throwable $e) {
            return ApiResponse::error('Slot already booked', 409);
        }
    }

    public function cancel($id)
    {
        $row = DailySchedule::find($id);
        if (! $row) {
            return ApiResponse::error('Booking not found', 404);
        }

        // Delete associated session if it exists (child table equivalent)
        \App\Models\TherapySession::where('patient_id', $row->patient_id)
            ->where('therapist_id', $row->therapist_id)
            ->where('slot_id', $row->slot_id)
            ->where('session_date', $row->date)
            ->delete();

        $row->delete();

        return ApiResponse::success(null, 'Cancelled');
    }

    public function availability(Request $request)
    {
        try {
            $myTherapistId = $this->myTherapistIdIfTherapist();
            if ($myTherapistId) {
                $this->validate($request, [
                    'date' => ['required', 'date'],
                ]);
            } else {
                $this->validate($request, [
                    'date' => ['required', 'date'],
                    'therapist_id' => ['required', 'integer', 'exists:therapists,id'],
                ]);
            }

            $date = (string) $request->input('date');
            $therapistId = $myTherapistId ?: (int) $request->input('therapist_id');

            $allSlots = TimeSlot::query()->where('is_active', true)->orderBy('start_time')->get();

            // Busy slots from therapist_schedule
            $blocked = TherapistSchedule::query()
                ->where('therapist_id', $therapistId)
                ->whereDate('date', $date)
                ->whereIn('status', ['busy', 'leave'])
                ->pluck('slot_id')
                ->all();

            // Already booked slots from daily_schedule (ignore scheduled rows of inactive patients)
            $booked = DailySchedule::query()
                ->where('therapist_id', $therapistId)
                ->whereDate('date', $date)
                ->occupyingSlot()
                ->pluck('slot_id')
                ->all();

            $unavailable = array_unique(array_merge($blocked, $booked));

            $freeSlots = $allSlots->filter(fn ($s) => ! in_array($s->id, $unavailable, true))->values();

            return ApiResponse::success($freeSlots, 'OK');
        } catch (ValidationException $e) {
            return ApiResponse::error('Validation failed', 422, $e->errors());
        }
    }

    /**
     * Check therapist availability for every day in a month for a given slot.
     * GET /scheduling/bulk-availability?therapist_id=1&month=2026-07&slot_id=3
     */
    public function bulkAvailability(Request $request)
    {
        try {
            $this->validate($request, [
                'therapist_id' => ['required', 'integer', 'exists:therapists,id'],
                'month'        => ['required', 'string', 'regex:/^\d{4}-\d{2}$/'],
                'slot_id'      => ['nullable', 'integer'],
            ]);

            $therapistId = (int) $request->input('therapist_id');
            $month       = (string) $request->input('month');
            $slotId      = $request->input('slot_id') ? (int) $request->input('slot_id') : null;

            [$year, $mon] = explode('-', $month);
            $daysInMonth = cal_days_in_month(CAL_GREGORIAN, (int)$mon, (int)$year);


            $totalSlots = TimeSlot::where('is_active', true)->count();
            $today      = Carbon::now()->toDateString();
            $result     = [];

            // If a specific slot is requested, load its time range for overlap detection
            $requestedSlot = null;
            if ($slotId) {
                $requestedSlot = TimeSlot::find($slotId);
            }

            // Load all booked slot time ranges (join with time_slots) so we can check overlaps
            // We load slot start_time/end_time via the TimeSlot model for all booked records in this month
            $bookedWithTimes = DailySchedule::query()
                ->where('therapist_id', $therapistId)
                ->whereYear('date', $year)
                ->whereMonth('date', (int)$mon)
                ->occupyingSlot()
                ->join('time_slots', 'daily_schedule.slot_id', '=', 'time_slots.id')
                ->get(['daily_schedule.date', 'time_slots.start_time', 'time_slots.end_time'])
                ->groupBy(fn ($r) => substr($r->date, 0, 10));

            $blockedWithTimes = TherapistSchedule::query()
                ->where('therapist_id', $therapistId)
                ->whereYear('date', $year)
                ->whereMonth('date', (int)$mon)
                ->whereIn('status', ['busy', 'leave'])
                ->join('time_slots', 'therapist_schedule.slot_id', '=', 'time_slots.id')
                ->get(['therapist_schedule.date', 'time_slots.start_time', 'time_slots.end_time'])
                ->groupBy(fn ($r) => substr($r->date, 0, 10));

            for ($day = 1; $day <= $daysInMonth; $day++) {
                $dateStr = $year . '-' . str_pad($mon, 2, '0', STR_PAD_LEFT) . '-' . str_pad($day, 2, '0', STR_PAD_LEFT);

                if ($dateStr <= $today) {
                    $result[$dateStr] = 'past';
                    continue;
                }

                // Merge all occupied time ranges for this date
                $occupiedRanges = collect($bookedWithTimes->get($dateStr, collect()))
                    ->merge(collect($blockedWithTimes->get($dateStr, collect())));

                if ($requestedSlot) {
                    // Check if any booked/blocked slot overlaps with the requested time slot
                    $reqStart = $requestedSlot->start_time; // e.g. "08:00:00"
                    $reqEnd   = $requestedSlot->end_time;   // e.g. "08:45:00"

                    $hasOverlap = $occupiedRanges->contains(function ($r) use ($reqStart, $reqEnd) {
                        // Overlap: existing.start < req.end  AND  existing.end > req.start
                        return $r->start_time < $reqEnd && $r->end_time > $reqStart;
                    });

                    $result[$dateStr] = $hasOverlap ? 'unavailable' : 'available';
                } else {
                    // No specific slot: unavailable if ALL slots are occupied
                    $result[$dateStr] = ($occupiedRanges->count() >= $totalSlots) ? 'unavailable' : 'available';
                }
            }

            return ApiResponse::success($result, 'OK');
        } catch (ValidationException $e) {
            return ApiResponse::error('Validation failed', 422, $e->errors());
        }
    }

    /**
     * Preview unique patient-therapist-slot combinations from a source month to carry forward.
     * GET /scheduling/carry-forward/preview?source_month=2026-10&target_month=2026-11
     */
    public function carryForwardPreview(Request $request)
    {
        try {
            $this->validate($request, [
                'source_month' => ['nullable', 'string', 'regex:/^\d{4}-\d{2}$/'],
                'target_month' => ['nullable', 'string', 'regex:/^\d{4}-\d{2}$/'],
            ]);

            $sourceMonth = (string) $request->input('source_month', Carbon::now()->subMonth()->format('Y-m'));
            $targetMonth = (string) $request->input('target_month', Carbon::now()->format('Y-m'));

            // Fetch unique combinations in source month
            $rawCombos = DB::table('daily_schedule as ds')
                ->join('patients as p', 'p.id', '=', 'ds.patient_id')
                ->join('therapists as t', 't.id', '=', 'ds.therapist_id')
                ->leftJoin('therapies as th', 'th.id', '=', 'ds.therapy_id')
                ->join('time_slots as ts', 'ts.id', '=', 'ds.slot_id')
                ->whereRaw("DATE_FORMAT(ds.date, '%Y-%m') = ?", [$sourceMonth])
                ->where('ds.status', '!=', 'cancelled')
                ->select([
                    'ds.patient_id',
                    'p.patient_name',
                    'p.phone as patient_phone',
                    'p.status as patient_status',
                    'ds.therapist_id',
                    't.name as therapist_name',
                    't.status as therapist_status',
                    'ds.therapy_id',
                    'th.therapy_name',
                    'th.short_name as therapy_short_name',
                    'ds.slot_id',
                    'ts.start_time',
                    'ts.end_time',
                    DB::raw("COUNT(DISTINCT ds.date) as source_sessions_count"),
                    DB::raw("GROUP_CONCAT(DISTINCT DAYOFWEEK(ds.date) ORDER BY DAYOFWEEK(ds.date)) as days_of_week"),
                ])
                ->groupBy([
                    'ds.patient_id',
                    'p.patient_name',
                    'p.phone',
                    'p.status',
                    'ds.therapist_id',
                    't.name',
                    't.status',
                    'ds.therapy_id',
                    'th.therapy_name',
                    'th.short_name',
                    'ds.slot_id',
                    'ts.start_time',
                    'ts.end_time',
                ])
                ->orderBy('t.name')
                ->orderBy('p.patient_name')
                ->orderBy('ts.start_time')
                ->get();

            // Check existing target month counts for each combination
            $targetBookings = DB::table('daily_schedule')
                ->whereRaw("DATE_FORMAT(date, '%Y-%m') = ?", [$targetMonth])
                ->where('status', '!=', 'cancelled')
                ->select([
                    'patient_id',
                    'therapist_id',
                    'slot_id',
                    DB::raw("COUNT(*) as target_count")
                ])
                ->groupBy(['patient_id', 'therapist_id', 'slot_id'])
                ->get()
                ->keyBy(fn ($item) => "{$item->patient_id}-{$item->therapist_id}-{$item->slot_id}");

            // Check active status in patient_therapies if present
            $patientTherapies = DB::table('patient_therapies')
                ->select(['patient_id', 'therapy_id', 'status'])
                ->get()
                ->groupBy('patient_id');

            // Holidays in target month
            $targetHolidaysCount = DB::table('holidays')
                ->whereRaw("DATE_FORMAT(holiday_date, '%Y-%m') = ?", [$targetMonth])
                ->where('status', 'active')
                ->count();

            [$targetYear, $targetMon] = explode('-', $targetMonth);
            $daysInTargetMonth = cal_days_in_month(CAL_GREGORIAN, (int)$targetMon, (int)$targetYear);

            $items = $rawCombos->map(function ($row) use ($targetBookings, $patientTherapies) {
                $key = "{$row->patient_id}-{$row->therapist_id}-{$row->slot_id}";
                $existingTargetCount = (int) ($targetBookings->get($key)->target_count ?? 0);

                // Days of week array (1=Sun, 2=Mon, ..., 7=Sat)
                $dowList = array_map('intval', explode(',', $row->days_of_week ?? ''));

                // Check patient therapy status
                $ptList = $patientTherapies->get($row->patient_id);
                $ptStatus = 'active';
                if ($ptList && $row->therapy_id) {
                    $matchingPt = $ptList->firstWhere('therapy_id', $row->therapy_id);
                    if ($matchingPt) {
                        $ptStatus = $matchingPt->status;
                    }
                }

                $isEligible = ($row->patient_status === 'active' && $row->therapist_status === 'active' && $ptStatus === 'active');
                $isAlreadyFullyBooked = $existingTargetCount >= 15;

                return [
                    'patient_id' => (int) $row->patient_id,
                    'patient_name' => $row->patient_name,
                    'patient_phone' => $row->patient_phone,
                    'patient_status' => $row->patient_status,
                    'therapist_id' => (int) $row->therapist_id,
                    'therapist_name' => $row->therapist_name,
                    'therapist_status' => $row->therapist_status,
                    'therapy_id' => $row->therapy_id ? (int) $row->therapy_id : null,
                    'therapy_name' => $row->therapy_name,
                    'therapy_short_name' => $row->therapy_short_name,
                    'slot_id' => (int) $row->slot_id,
                    'start_time' => $row->start_time,
                    'end_time' => $row->end_time,
                    'days_of_week' => $dowList,
                    'source_sessions_count' => (int) $row->source_sessions_count,
                    'target_existing_count' => $existingTargetCount,
                    'patient_therapy_status' => $ptStatus,
                    'is_eligible' => $isEligible,
                    'default_selected' => $isEligible && !$isAlreadyFullyBooked,
                ];
            });

            return ApiResponse::success([
                'source_month' => $sourceMonth,
                'target_month' => $targetMonth,
                'total_combinations' => $items->count(),
                'target_holidays_count' => $targetHolidaysCount,
                'items' => $items,
            ], 'Carry forward preview loaded');
        } catch (ValidationException $e) {
            return ApiResponse::error('Validation failed', 422, $e->errors());
        } catch (\Throwable $e) {
            return ApiResponse::error('Preview failed: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Generate bookings for the selected combinations in the target month.
     * POST /scheduling/carry-forward/generate
     */
    public function carryForwardGenerate(Request $request)
    {
        try {
            $this->validate($request, [
                'target_month' => ['required', 'string', 'regex:/^\d{4}-\d{2}$/'],
                'skip_holidays' => ['nullable', 'boolean'],
                'skip_therapist_leaves' => ['nullable', 'boolean'],
                'combinations' => ['required', 'array', 'min:1'],
                'combinations.*.patient_id' => ['required', 'integer', 'exists:patients,id'],
                'combinations.*.therapist_id' => ['required', 'integer', 'exists:therapists,id'],
                'combinations.*.therapy_id' => ['nullable', 'integer'],
                'combinations.*.slot_id' => ['required', 'integer', 'exists:time_slots,id'],
                'combinations.*.days_of_week' => ['nullable', 'array'],
            ]);

            $targetMonth = (string) $request->input('target_month');
            $skipHolidays = $request->input('skip_holidays', true);
            $skipLeaves = $request->input('skip_therapist_leaves', true);
            $combinations = $request->input('combinations');
            $authUserId = null;
            try {
                $authUserId = Auth::id() ?: 1;
            } catch (\Throwable $e) {
                $authUserId = 1;
            }

            [$year, $mon] = explode('-', $targetMonth);
            $daysInMonth = cal_days_in_month(CAL_GREGORIAN, (int)$mon, (int)$year);

            // Load active holidays in target month
            $holidayDates = [];
            if ($skipHolidays) {
                $holidayDates = DB::table('holidays')
                    ->whereRaw("DATE_FORMAT(holiday_date, '%Y-%m') = ?", [$targetMonth])
                    ->where('status', 'active')
                    ->pluck('holiday_date')
                    ->map(fn ($d) => substr($d, 0, 10))
                    ->all();
            }

            // Load approved therapist leaves in target month
            $therapistLeaves = [];
            if ($skipLeaves) {
                $leavesRaw = DB::table('therapist_leaves')
                    ->whereRaw("DATE_FORMAT(leave_date, '%Y-%m') = ?", [$targetMonth])
                    ->where('status', 'approved')
                    ->get(['therapist_id', 'leave_date']);
                foreach ($leavesRaw as $lr) {
                    $therapistLeaves[$lr->therapist_id][] = substr($lr->leave_date, 0, 10);
                }
            }

            // Load existing bookings in target month
            $existingRows = DB::table('daily_schedule')
                ->whereRaw("DATE_FORMAT(date, '%Y-%m') = ?", [$targetMonth])
                ->get(['date', 'slot_id', 'therapist_id', 'patient_id', 'status'])
                ->keyBy(fn ($r) => substr($r->date, 0, 10)."_{$r->slot_id}_{$r->therapist_id}_{$r->patient_id}");

            $createdCount = 0;
            $reopenedCount = 0;
            $skippedHolidaysCount = 0;
            $skippedExistingCount = 0;
            $skippedLeavesCount = 0;

            $now = Carbon::now();
            $rowsToInsert = [];

            DB::beginTransaction();

            foreach ($combinations as $combo) {
                $patientId = (int) $combo['patient_id'];
                $therapistId = (int) $combo['therapist_id'];
                $therapyId = !empty($combo['therapy_id']) ? (int) $combo['therapy_id'] : null;
                $slotId = (int) $combo['slot_id'];
                $allowedDaysOfWeek = !empty($combo['days_of_week']) ? array_map('intval', $combo['days_of_week']) : [2, 3, 4, 5, 6, 7];

                for ($day = 1; $day <= $daysInMonth; $day++) {
                    $dateStr = sprintf('%04d-%02d-%02d', (int)$year, (int)$mon, $day);
                    $carbonDate = Carbon::createFromDate((int)$year, (int)$mon, $day);
                    // Carbon dayOfWeek: 0 (Sun) - 6 (Sat) -> add 1 to match MySQL DAYOFWEEK (1=Sun, 7=Sat)
                    $dow = $carbonDate->dayOfWeek + 1;

                    if (!in_array($dow, $allowedDaysOfWeek, true)) {
                        continue;
                    }

                    // Check holiday
                    if ($skipHolidays && in_array($dateStr, $holidayDates, true)) {
                        $skippedHolidaysCount++;
                        continue;
                    }

                    // Check therapist leave
                    if ($skipLeaves && isset($therapistLeaves[$therapistId]) && in_array($dateStr, $therapistLeaves[$therapistId], true)) {
                        $skippedLeavesCount++;
                        continue;
                    }

                    $key = "{$dateStr}_{$slotId}_{$therapistId}_{$patientId}";
                    if ($existingRows->has($key)) {
                        $existing = $existingRows->get($key);
                        if ($existing->status === 'cancelled') {
                            DB::table('daily_schedule')
                                ->where('date', $dateStr)
                                ->where('slot_id', $slotId)
                                ->where('therapist_id', $therapistId)
                                ->where('patient_id', $patientId)
                                ->update([
                                    'status' => 'scheduled',
                                    'therapy_id' => $therapyId,
                                    'updated_at' => $now,
                                ]);
                            $reopenedCount++;
                        } else {
                            $skippedExistingCount++;
                        }
                        continue;
                    }

                    $rowsToInsert[] = [
                        'date' => $dateStr,
                        'slot_id' => $slotId,
                        'patient_id' => $patientId,
                        'therapist_id' => $therapistId,
                        'therapy_id' => $therapyId,
                        'status' => 'scheduled',
                        'created_by' => $authUserId,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];

                    $existingRows->put($key, (object)['status' => 'scheduled']);
                    $createdCount++;

                    if (count($rowsToInsert) >= 200) {
                        DB::table('daily_schedule')->insert($rowsToInsert);
                        $rowsToInsert = [];
                    }
                }
            }

            if (!empty($rowsToInsert)) {
                DB::table('daily_schedule')->insert($rowsToInsert);
            }

            DB::commit();

            $message = $createdCount > 0 
                ? "Successfully carried forward {$createdCount} bookings to {$targetMonth}!"
                : "All {$skippedExistingCount} selected sessions already exist in {$targetMonth}. No duplicates were created.";

            return ApiResponse::success([
                'created' => $createdCount,
                'reopened' => $reopenedCount,
                'skipped_existing' => $skippedExistingCount,
                'skipped_holidays' => $skippedHolidaysCount,
                'skipped_leaves' => $skippedLeavesCount,
                'target_month' => $targetMonth,
            ], $message);
        } catch (ValidationException $e) {
            return ApiResponse::error('Validation failed', 422, $e->errors());
        } catch (\Throwable $e) {
            DB::rollBack();
            return ApiResponse::error('Carry forward failed: ' . $e->getMessage(), 500);
        }
    }

    private function myTherapistIdIfTherapist(): ?int
    {
        $user = Auth::user();
        if (! $user) {
            return null;
        }
        $user->loadMissing('role');
        if (($user->role?->role_type ?? null) !== 'therapist') {
            return null;
        }

        return Therapist::query()->where('user_id', $user->id)->value('id');
    }

    private function attachSessionTimes($rows, string $date)
    {
        $sessions = TherapySession::query()
            ->whereDate('session_date', $date)
            ->get()
            ->groupBy(fn ($session) => $session->therapist_id.'-'.$session->slot_id);

        return $rows->map(function ($row) use ($sessions) {
            $session = $sessions->get($row->therapist_id.'-'.$row->slot_id)?->first();
            $row->setAttribute('start_time', $session->start_time ?? null);
            $row->setAttribute('end_time', $session->end_time ?? null);
            $row->setAttribute('duration', $session->duration ?? null);
            return $row;
        });
    }
}

