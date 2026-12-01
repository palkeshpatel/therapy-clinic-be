<?php

namespace App\Http\Controllers\Api\V1;

use App\Helpers\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\Invoice;
use App\Models\TherapySession;
use App\Models\DailySchedule;
use App\Models\PatientTherapy;
use Illuminate\Http\Request;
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

    private function getReportData($from, $to)
    {
        $schedules = DailySchedule::query()
            ->with(['patient', 'therapist', 'therapy', 'patient.therapies'])
            ->whereBetween('date', [$from, $to])
            ->where('status', '!=', 'cancelled')
            ->get();
            
        $data = [];
        
        foreach ($schedules as $schedule) {
            $sessionAmount = 0;
            $billingType = 'session';
            
            // Find the matching patient therapy
            $patientTherapy = null;
            if ($schedule->patient && $schedule->therapy_id) {
                $patientTherapy = $schedule->patient->therapies->firstWhere('therapy_id', $schedule->therapy_id);
            }
            
            if ($patientTherapy) {
                $billingType = $patientTherapy->billing_type;
                if ($billingType === 'monthly') {
                    $days = $patientTherapy->number_of_days ?: 26;
                    $sessionAmount = $patientTherapy->fee / $days;
                } else {
                    $sessionAmount = $patientTherapy->fee;
                }
            }
            
            $data[] = [
                'schedule' => $schedule,
                'session_amount' => $sessionAmount,
                'billing_type' => $billingType
            ];
        }
        
        return $data;
    }

    public function patientWise(Request $request)
    {
        try {
            $this->validate($request, [
                'from' => ['required', 'date'],
                'to' => ['required', 'date'],
            ]);

            $data = $this->getReportData($request->input('from'), $request->input('to'));
            
            $grouped = [];
            foreach ($data as $row) {
                $schedule = $row['schedule'];
                if (!$schedule->patient) continue;
                
                $patientId = $schedule->patient_id;
                if (!isset($grouped[$patientId])) {
                    $grouped[$patientId] = [
                        'patient_id' => $patientId,
                        'patient_name' => $schedule->patient->patient_name,
                        'total_sessions' => 0,
                        'total_amount' => 0,
                        'therapies' => [],
                        'session_amounts' => [],
                        'raw_sessions' => [],
                    ];
                }
                
                $grouped[$patientId]['total_sessions']++;
                $grouped[$patientId]['total_amount'] += $row['session_amount'];
                
                if ($schedule->therapy) {
                    $grouped[$patientId]['therapies'][$schedule->therapy->therapy_name] = true;
                }
                
                if ($row['session_amount'] > 0) {
                    $amt = round($row['session_amount'], 2);
                    $grouped[$patientId]['session_amounts'][$amt] = true;
                }
                $grouped[$patientId]['raw_sessions'][] = [
                    'date' => $schedule->date,
                    'status' => $schedule->status,
                    'therapy' => $schedule->therapy ? $schedule->therapy->therapy_name : '-',
                    'therapist' => $schedule->therapist ? $schedule->therapist->name : '-',
                    'amount' => round($row['session_amount'], 2)
                ];
            }
            
            $result = array_values(array_map(function($g) {
                $g['therapies'] = array_keys($g['therapies']);
                $g['session_amounts'] = array_keys($g['session_amounts']);
                $g['total_amount'] = round($g['total_amount'], 2);
                return $g;
            }, $grouped));

            return ApiResponse::success($result, 'OK');
        } catch (ValidationException $e) {
            return ApiResponse::error('Validation failed', 422, $e->errors());
        }
    }

    public function therapistWise(Request $request)
    {
        try {
            $this->validate($request, [
                'from' => ['required', 'date'],
                'to' => ['required', 'date'],
            ]);

            $data = $this->getReportData($request->input('from'), $request->input('to'));
            
            $grouped = [];
            foreach ($data as $row) {
                $schedule = $row['schedule'];
                if (!$schedule->therapist) continue;
                
                $therapistId = $schedule->therapist_id;
                if (!isset($grouped[$therapistId])) {
                    $grouped[$therapistId] = [
                        'therapist_id' => $therapistId,
                        'therapist_name' => $schedule->therapist->name,
                        'total_sessions' => 0,
                        'total_amount' => 0,
                        'therapies' => [],
                        'patients' => [],
                        'session_amounts' => [],
                        'raw_sessions' => [],
                    ];
                }
                
                $grouped[$therapistId]['total_sessions']++;
                $grouped[$therapistId]['total_amount'] += $row['session_amount'];
                
                if ($schedule->therapy) {
                    $grouped[$therapistId]['therapies'][$schedule->therapy->therapy_name] = true;
                }
                if ($schedule->patient) {
                    $grouped[$therapistId]['patients'][$schedule->patient_id] = true;
                }
                
                if ($row['session_amount'] > 0) {
                    $amt = round($row['session_amount'], 2);
                    $grouped[$therapistId]['session_amounts'][$amt] = true;
                }
                $grouped[$therapistId]['raw_sessions'][] = [
                    'date' => $schedule->date,
                    'status' => $schedule->status,
                    'patient' => $schedule->patient ? $schedule->patient->patient_name : '-',
                    'therapy' => $schedule->therapy ? $schedule->therapy->therapy_name : '-',
                    'amount' => round($row['session_amount'], 2)
                ];
            }
            
            $result = array_values(array_map(function($g) {
                $g['therapies'] = array_keys($g['therapies']);
                // patient_ids lets the UI count unique patients across rows without double counting.
                $g['patient_ids'] = array_keys($g['patients']);
                $g['patients'] = count($g['patient_ids']);
                $g['session_amounts'] = array_keys($g['session_amounts']);
                $g['total_amount'] = round($g['total_amount'], 2);
                return $g;
            }, $grouped));

            return ApiResponse::success($result, 'OK');
        } catch (ValidationException $e) {
            return ApiResponse::error('Validation failed', 422, $e->errors());
        }
    }

    public function therapyWise(Request $request)
    {
        try {
            $this->validate($request, [
                'from' => ['required', 'date'],
                'to' => ['required', 'date'],
            ]);

            $data = $this->getReportData($request->input('from'), $request->input('to'));
            
            $grouped = [];
            foreach ($data as $row) {
                $schedule = $row['schedule'];
                if (!$schedule->therapy) continue;
                
                $therapyId = $schedule->therapy_id;
                if (!isset($grouped[$therapyId])) {
                    $grouped[$therapyId] = [
                        'therapy_id' => $therapyId,
                        'therapy_name' => $schedule->therapy->therapy_name,
                        'total_sessions' => 0,
                        'total_amount' => 0,
                        'patients' => [],
                        'session_amounts' => [],
                        'raw_sessions' => [],
                    ];
                }
                
                $grouped[$therapyId]['total_sessions']++;
                $grouped[$therapyId]['total_amount'] += $row['session_amount'];
                
                if ($schedule->patient) {
                    $grouped[$therapyId]['patients'][$schedule->patient_id] = true;
                }
                
                if ($row['session_amount'] > 0) {
                    $amt = round($row['session_amount'], 2);
                    $grouped[$therapyId]['session_amounts'][$amt] = true;
                }
                $grouped[$therapyId]['raw_sessions'][] = [
                    'date' => $schedule->date,
                    'status' => $schedule->status,
                    'patient' => $schedule->patient ? $schedule->patient->patient_name : '-',
                    'therapist' => $schedule->therapist ? $schedule->therapist->name : '-',
                    'amount' => round($row['session_amount'], 2)
                ];
            }
            
            $result = array_values(array_map(function($g) {
                // patient_ids lets the UI count unique patients across rows without double counting.
                $g['patient_ids'] = array_keys($g['patients']);
                $g['patients'] = count($g['patient_ids']);
                $g['session_amounts'] = array_keys($g['session_amounts']);
                $g['total_amount'] = round($g['total_amount'], 2);
                return $g;
            }, $grouped));

            return ApiResponse::success($result, 'OK');
        } catch (ValidationException $e) {
            return ApiResponse::error('Validation failed', 422, $e->errors());
        }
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

