<?php

namespace App\Http\Controllers\Api\V1;

use App\Helpers\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\Invoice;
use App\Models\TherapySession;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ReportController extends Controller
{
    public function revenue(Request $request)
    {
        try {
            $this->validate($request, [
                'from' => ['required', 'date'],
                'to' => ['required', 'date'],
                'group_by' => ['nullable', Rule::in(['day', 'month'])],
            ]);

            $from = (string) $request->input('from');
            $to = (string) $request->input('to');
            $groupBy = (string) ($request->input('group_by') ?? 'day');

            $format = $groupBy === 'month' ? '%Y-%m' : '%Y-%m-%d';

            $rows = Invoice::query()
                ->selectRaw("DATE_FORMAT(invoice_date, '{$format}') as period, SUM(paid_amount) as revenue")
                ->whereBetween('invoice_date', [$from, $to])
                ->groupBy('period')
                ->orderBy('period')
                ->get();

            return ApiResponse::success($rows, 'OK');
        } catch (ValidationException $e) {
            return ApiResponse::error('Validation failed', 422, $e->errors());
        }
    }

    /**
     * Attendance report: what was booked vs. what was actually done.
     * No money here on purpose; billing lives on the Billing screen.
     *
     * Every booking in the range falls in exactly one bucket:
     *  - done:       marked completed
     *  - not_marked: a past day, still "scheduled"/"in progress" (nobody closed it)
     *  - upcoming:   today or later, not completed yet
     *  - cancelled:  cancelled
     *
     * completion_rate = done / all non-cancelled bookings dated up to today,
     * so "today" reads as progress so far (e.g. 28 of 86 = 33%).
     */
    public function overview(Request $request)
    {
        try {
            $this->validate($request, [
                'from' => ['required', 'date'],
                'to' => ['required', 'date', 'after_or_equal:from'],
                // Client's local date, so "today" matches the clinic's timezone.
                'today' => ['nullable', 'date'],
            ]);
        } catch (ValidationException $e) {
            return ApiResponse::error('Validation failed', 422, $e->errors());
        }

        $from = Carbon::parse($request->input('from'))->toDateString();
        $to = Carbon::parse($request->input('to'))->toDateString();
        $today = Carbon::parse($request->input('today') ?: Carbon::today())->toDateString();

        $rows = DB::table('daily_schedule as ds')
            ->leftJoin('patients as p', 'p.id', '=', 'ds.patient_id')
            ->leftJoin('therapists as t', 't.id', '=', 'ds.therapist_id')
            ->leftJoin('therapies as th', 'th.id', '=', 'ds.therapy_id')
            ->leftJoin('time_slots as ts', 'ts.id', '=', 'ds.slot_id')
            ->whereBetween('ds.date', [$from, $to])
            ->orderBy('ds.date')
            ->orderBy('ts.start_time')
            ->get([
                'ds.id', 'ds.date', 'ds.status',
                'ds.patient_id', 'p.patient_name',
                'ds.therapist_id', 't.name as therapist_name',
                'ds.therapy_id', 'th.therapy_name',
                'ts.start_time', 'ts.end_time',
            ]);

        $bookings = [];
        foreach ($rows as $r) {
            $date = substr((string) $r->date, 0, 10);
            if (in_array($r->status, ['completed', 'force_completed'], true)) {
                $state = 'done';
            } elseif ($r->status === 'cancelled') {
                $state = 'cancelled';
            } elseif ($date < $today) {
                $state = 'not_marked';
            } else {
                $state = 'upcoming';
            }

            $bookings[] = [
                'id' => (int) $r->id,
                'date' => $date,
                'time' => $r->start_time ? substr((string) $r->start_time, 0, 5) : null,
                'end_time' => $r->end_time ? substr((string) $r->end_time, 0, 5) : null,
                'state' => $state,
                'patient_id' => (int) $r->patient_id,
                'patient' => $r->patient_name ?? '-',
                'therapist_id' => (int) $r->therapist_id,
                'therapist' => $r->therapist_name ?? '-',
                'therapy_id' => $r->therapy_id ? (int) $r->therapy_id : null,
                'therapy' => $r->therapy_name ?? '-',
            ];
        }

        // "due" = non-cancelled bookings dated today or earlier; only used for completion_rate.
        $blank = ['done' => 0, 'not_marked' => 0, 'upcoming' => 0, 'cancelled' => 0, 'due' => 0];
        $summary = $blank;
        $therapists = [];
        $therapies = [];
        $patientsSeen = [];

        foreach ($bookings as $b) {
            $s = $b['state'];
            $isDue = $s !== 'cancelled' && $b['date'] <= $today;
            $summary[$s]++;
            $summary['due'] += (int) $isDue;
            if ($s === 'done') {
                $patientsSeen[$b['patient_id']] = true;
            }

            $pid = $b['patient_id'];

            $tid = $b['therapist_id'];
            $therapists[$tid] ??= ['id' => $tid, 'name' => $b['therapist'], 'patient_ids' => []] + $blank;
            $therapists[$tid][$s]++;
            $therapists[$tid]['due'] += (int) $isDue;
            $therapists[$tid]['patient_ids'][$pid] = true;

            if ($b['therapy_id']) {
                $thid = $b['therapy_id'];
                $therapies[$thid] ??= ['id' => $thid, 'name' => $b['therapy'], 'patient_ids' => [], 'therapist_ids' => []] + $blank;
                $therapies[$thid][$s]++;
                $therapies[$thid]['due'] += (int) $isDue;
                $therapies[$thid]['patient_ids'][$pid] = true;
                $therapies[$thid]['therapist_ids'][$tid] = true;
            }
        }

        // Therapist presence: days with a check-in, worked minutes from completed punch pairs, and approved leave days.
        $attendanceStats = DB::table('therapist_attendance')
            ->whereBetween('date', [$from, $to])
            ->whereNotNull('check_in')
            ->selectRaw('
                therapist_id,
                COUNT(DISTINCT date) as days_present,
                COALESCE(SUM(CASE WHEN check_out IS NOT NULL AND check_out > check_in THEN TIMESTAMPDIFF(SECOND, check_in, check_out) ELSE 0 END), 0) as worked_seconds,
                SUM(CASE WHEN check_out IS NULL THEN 1 ELSE 0 END) as open_punches
            ')
            ->groupBy('therapist_id')
            ->get()
            ->keyBy('therapist_id');
        $leaves = DB::table('therapist_leaves')
            ->whereBetween('leave_date', [$from, $to])
            ->where('status', 'approved')
            ->selectRaw('therapist_id, COUNT(DISTINCT leave_date) as c')
            ->groupBy('therapist_id')
            ->pluck('c', 'therapist_id');

        // Sets completion_rate and drops the internal "due" counter.
        $rate = function (array &$g) {
            $g['completion_rate'] = $g['due'] > 0 ? (int) round($g['done'] * 100 / $g['due']) : null;
            unset($g['due']);
        };

        $therapists = array_map(function ($g) use ($rate, $attendanceStats, $leaves) {
            $g['patients'] = count($g['patient_ids']);
            unset($g['patient_ids']);
            $att = $attendanceStats[$g['id']] ?? null;
            $g['days_present'] = $att ? (int) $att->days_present : 0;
            $g['working_minutes'] = $att ? (int) round(((int) $att->worked_seconds) / 60) : 0;
            $g['has_open_punch'] = $att ? ((int) $att->open_punches > 0) : false;
            $g['leave_days'] = (int) ($leaves[$g['id']] ?? 0);
            $rate($g);
            return $g;
        }, array_values($therapists));

        $therapies = array_map(function ($g) use ($rate) {
            $g['patients'] = count($g['patient_ids']);
            $g['therapists'] = count($g['therapist_ids']);
            unset($g['patient_ids'], $g['therapist_ids']);
            $rate($g);
            return $g;
        }, array_values($therapies));

        $byName = fn ($a, $b) => strcasecmp($a['name'], $b['name']);
        usort($therapists, $byName);
        usort($therapies, $byName);

        $summary['patients_seen'] = count($patientsSeen);
        $rate($summary);

        return ApiResponse::success([
            'from' => $from,
            'to' => $to,
            'today' => $today,
            'summary' => $summary,
            'therapists' => $therapists,
            'therapies' => $therapies,
            'bookings' => $bookings,
        ], 'OK');
    }

    public function sessions(Request $request)
    {
        try {
            $this->validate($request, [
                'from' => ['required', 'date'],
                'to' => ['required', 'date'],
            ]);

            $from = (string) $request->input('from');
            $to = (string) $request->input('to');

            $rows = TherapySession::query()
                ->with(['patient', 'therapist', 'therapy'])
                ->whereBetween('session_date', [$from, $to])
                ->orderByDesc('session_date')
                ->get();

            return ApiResponse::success($rows, 'OK');
        } catch (ValidationException $e) {
            return ApiResponse::error('Validation failed', 422, $e->errors());
        }
    }

    public function outstandingInvoices()
    {
        $rows = Invoice::query()
            ->with('patient')
            ->whereIn('status', ['pending', 'partial'])
            ->orderByDesc('invoice_date')
            ->get();

        return ApiResponse::success($rows, 'OK');
    }

    public function therapistPerformance(Request $request)
    {
        try {
            $this->validate($request, [
                'from' => ['required', 'date'],
                'to' => ['required', 'date'],
            ]);

            $from = (string) $request->input('from');
            $to = (string) $request->input('to');

            $rows = TherapySession::query()
                ->selectRaw('therapist_id, COUNT(*) as total_sessions')
                ->whereBetween('session_date', [$from, $to])
                ->groupBy('therapist_id')
                ->orderByDesc('total_sessions')
                ->with('therapist')
                ->get();

            return ApiResponse::success($rows, 'OK');
        } catch (ValidationException $e) {
            return ApiResponse::error('Validation failed', 422, $e->errors());
        }
    }
}

