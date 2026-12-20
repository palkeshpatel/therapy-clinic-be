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
                'ds.id', 'ds.date', 'ds.status', 'ds.patient_attendance',
                'ds.patient_id', 'p.patient_name',
                'ds.therapist_id', 't.name as therapist_name',
                'ds.therapy_id', 'th.therapy_name',
                'ts.start_time', 'ts.end_time',
            ]);

        $bookings = [];
        foreach ($rows as $r) {
            $date = substr((string) $r->date, 0, 10);
            if ($r->status === 'completed') {
                $state = 'completed';
                $legacyState = 'done';
            } elseif ($r->status === 'force_completed') {
                $state = 'force_completed';
                $legacyState = 'done';
            } elseif ($r->status === 'cancelled') {
                $state = 'cancelled';
                $legacyState = 'cancelled';
            } else {
                $state = 'not_completed';
                $legacyState = $date < $today ? 'not_marked' : 'upcoming';
            }

            $bookings[] = [
                'id' => (int) $r->id,
                'date' => $date,
                'time' => $r->start_time ? substr((string) $r->start_time, 0, 5) : null,
                'end_time' => $r->end_time ? substr((string) $r->end_time, 0, 5) : null,
                'state' => $state,
                'patient_attendance' => $r->patient_attendance,
                'legacy_state' => $legacyState,
                'patient_id' => (int) $r->patient_id,
                'patient' => $r->patient_name ?? '-',
                'therapist_id' => (int) $r->therapist_id,
                'therapist' => $r->therapist_name ?? '-',
                'therapy_id' => $r->therapy_id ? (int) $r->therapy_id : null,
                'therapy' => $r->therapy_name ?? '-',
            ];
        }

        // "due" = non-cancelled bookings dated today or earlier; only used for completion_rate.
        $blank = [
            'done' => 0,
            'completed' => 0,
            'force_completed' => 0,
            'not_completed' => 0,
            'total_sessions' => 0,
            'not_marked' => 0,
            'upcoming' => 0,
            'cancelled' => 0,
            'due' => 0,
        ];
        $summary = $blank;
        $therapists = [];
        $therapies = [];
        $patientsSeen = [];

        foreach ($bookings as &$b) {
            $s = $b['state'];
            $ls = $b['legacy_state'];
            unset($b['legacy_state']);

            $isDue = $s !== 'cancelled' && $b['date'] <= $today;
            $summary[$s]++;
            if ($s !== 'cancelled') {
                $summary['total_sessions']++;
            }
            $summary[$ls]++;
            $summary['due'] += (int) $isDue;
            if ($ls === 'done') {
                $patientsSeen[$b['patient_id']] = true;
            }

            $pid = $b['patient_id'];

            $tid = $b['therapist_id'];
            $therapists[$tid] ??= ['id' => $tid, 'name' => $b['therapist'], 'patient_ids' => []] + $blank;
            $therapists[$tid][$s]++;
            if ($s !== 'cancelled') {
                $therapists[$tid]['total_sessions']++;
            }
            $therapists[$tid][$ls]++;
            $therapists[$tid]['due'] += (int) $isDue;
            $therapists[$tid]['patient_ids'][$pid] = true;

            if ($b['therapy_id']) {
                $thid = $b['therapy_id'];
                $therapies[$thid] ??= ['id' => $thid, 'name' => $b['therapy'], 'patient_ids' => [], 'therapist_ids' => []] + $blank;
                $therapies[$thid][$s]++;
                if ($s !== 'cancelled') {
                    $therapies[$thid]['total_sessions']++;
                }
                $therapies[$thid][$ls]++;
                $therapies[$thid]['due'] += (int) $isDue;
                $therapies[$thid]['patient_ids'][$pid] = true;
                $therapies[$thid]['therapist_ids'][$tid] = true;
            }
        }
        unset($b);

        // Therapist presence & punch timeline: punch in/out, breaks, and worked minutes.
        $attendanceRows = DB::table('therapist_attendance')
            ->whereBetween('date', [$from, $to])
            ->whereNotNull('check_in')
            ->orderBy('therapist_id')
            ->orderBy('date')
            ->orderBy('check_in')
            ->orderBy('id')
            ->get(['therapist_id', 'date', 'check_in', 'check_out', 'reason']);

        $attendanceByTherapist = [];
        foreach ($attendanceRows as $ar) {
            $tid = (int) $ar->therapist_id;
            $d = substr((string) $ar->date, 0, 10);
            $attendanceByTherapist[$tid][$d][] = $ar;
        }

        $isSingleDay = $from === $to;
        $attendanceStats = [];
        foreach ($attendanceByTherapist as $tid => $daysMap) {
            $days = [];
            foreach ($daysMap as $date => $dayRecords) {
                $days[] = $this->attendanceDay($date, $dayRecords);
            }

            $breaks = [];
            foreach ($days as $day) {
                foreach ($day['breaks'] as $br) {
                    // Range totals only count closed breaks; an open "on break" is a single-day status.
                    if ($isSingleDay || $br['to'] !== null) {
                        $breaks[] = $br;
                    }
                }
            }
            $single = $isSingleDay ? ($days[0] ?? null) : null;

            $attendanceStats[$tid] = [
                'days_present' => count($daysMap),
                'working_minutes' => (int) round(array_sum(array_column($days, 'working_seconds')) / 60),
                'break_minutes' => (int) round(array_sum(array_column($days, 'break_seconds')) / 60),
                'break_count' => array_sum(array_column($days, 'break_count')),
                'breaks' => $breaks,
                'has_open_punch' => in_array(true, array_column($days, 'has_open_punch'), true),
                'punch_in' => $single['punch_in'] ?? null,
                'punch_out' => $single['punch_out'] ?? null,
                'punch_out_status' => $single['punch_out_status'] ?? null,
                'days' => array_map(function ($d) {
                    $d['working_minutes'] = (int) round($d['working_seconds'] / 60);
                    $d['break_minutes'] = (int) round($d['break_seconds'] / 60);
                    unset($d['working_seconds'], $d['break_seconds']);
                    return $d;
                }, $days),
            ];
        }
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
            $g['days_present'] = $att['days_present'] ?? 0;
            $g['working_minutes'] = $att['working_minutes'] ?? 0;
            $g['break_minutes'] = $att['break_minutes'] ?? 0;
            $g['break_count'] = $att['break_count'] ?? 0;
            $g['breaks'] = $att['breaks'] ?? [];
            $g['has_open_punch'] = $att['has_open_punch'] ?? false;
            $g['punch_in'] = $att['punch_in'] ?? null;
            $g['punch_out'] = $att['punch_out'] ?? null;
            $g['punch_out_status'] = $att['punch_out_status'] ?? null;
            $g['days'] = $att['days'] ?? [];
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

    /**
     * Punch timeline for one therapist on one day: first punch-in, final punch-out,
     * breaks between punches, and worked time (manual punch-outs only).
     */
    private function attendanceDay(string $date, array $dayRecords): array
    {
        $workedSeconds = 0;
        $breakSeconds = 0;
        $breakCount = 0;
        $breaks = [];
        $hasOpenPunch = false;
        $punchOut = null;
        $punchOutStatus = null;
        $count = count($dayRecords);
        $punchIn = $count > 0 ? Carbon::parse($dayRecords[0]->check_in, 'UTC')->toIso8601String() : null;

        for ($i = 0; $i < $count; $i++) {
            $rec = $dayRecords[$i];
            $inAt = Carbon::parse($rec->check_in, 'UTC');
            $outAt = $rec->check_out ? Carbon::parse($rec->check_out, 'UTC') : null;
            $isAutoOut = $outAt && str_starts_with(strtolower((string) $rec->reason), 'auto punch-out');
            $isManualOut = $outAt && ! $isAutoOut;

            if ($isManualOut) {
                $diff = $outAt->getTimestamp() - $inAt->getTimestamp();
                if ($diff > 0) {
                    $workedSeconds += $diff;
                }
            } else {
                $hasOpenPunch = true;
            }

            $nextRec = $dayRecords[$i + 1] ?? null;
            if ($isManualOut && $nextRec) {
                $nextIn = Carbon::parse($nextRec->check_in, 'UTC');
                $gap = $nextIn->getTimestamp() - $outAt->getTimestamp();
                if ($gap > 0) {
                    $breakSeconds += $gap;
                    $breakCount++;
                    $breaks[] = [
                        'from' => $outAt->toIso8601String(),
                        'to' => $nextIn->toIso8601String(),
                    ];
                }
            } elseif ($i === $count - 1) {
                if (! $isManualOut) {
                    $punchOutStatus = 'missing';
                } elseif (! $rec->reason || $rec->reason === 'Shift End') {
                    $punchOut = $outAt->toIso8601String();
                    $punchOutStatus = 'out';
                } else {
                    $punchOutStatus = 'on_break';
                    $breaks[] = [
                        'from' => $outAt->toIso8601String(),
                        'to' => null,
                    ];
                }
            }
        }

        return [
            'date' => $date,
            'punch_in' => $punchIn,
            'punch_out' => $punchOut,
            'punch_out_status' => $punchOutStatus,
            'working_seconds' => $workedSeconds,
            'break_seconds' => $breakSeconds,
            'break_count' => $breakCount,
            'breaks' => $breaks,
            'has_open_punch' => $hasOpenPunch,
        ];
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

