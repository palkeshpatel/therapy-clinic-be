<?php

namespace App\Http\Controllers\Api\V1;

use App\Helpers\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\Patient;
use App\Models\PatientIntake;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class PatientIntakeController extends Controller
{
    public function index(Request $request)
    {
        $perPage = (int) ($request->input('per_page', 15));
        $perPage = max(1, min(100, $perPage));

        $query = PatientIntake::query()
            ->with(['patient:id,patient_name,phone,gender']);

        if ($search = trim((string) $request->input('search', ''))) {
            $query->whereHas('patient', function ($q) use ($search) {
                $q->where('patient_name', 'like', "%{$search}%");
            })->orWhere('child_name', 'like', "%{$search}%");
        }

        if ($status = trim((string) $request->input('status', ''))) {
            $query->where('status', $status);
        }

        $sortBy = (string) $request->input('sort_by', 'created_at');
        $sortDir = strtolower((string) $request->input('sort_dir', 'desc')) === 'asc' ? 'asc' : 'desc';
        $allowedSort = ['id', 'date_of_assessment', 'status', 'created_at', 'updated_at'];
        if (! in_array($sortBy, $allowedSort, true)) {
            $sortBy = 'created_at';
        }
        $query->orderBy($sortBy, $sortDir);

        return ApiResponse::paginate($query->paginate($perPage), 'OK');
    }

    public function show($id)
    {
        $intake = PatientIntake::with(['patient', 'pedigree'])->find($id);

        if (! $intake) {
            return ApiResponse::error('Intake form not found', 404);
        }

        return ApiResponse::success($intake);
    }

    public function store(Request $request)
    {
        try {
            $rules = [
                'patient_id' => ['required', 'integer', 'exists:patients,id', 'unique:patient_intakes,patient_id'],
                'date_of_assessment' => ['nullable', 'date'],
                'status' => ['nullable', Rule::in(['draft', 'completed'])],
            ];

            $this->validate($request, $rules);

            $patient = Patient::findOrFail($request->input('patient_id'));

            // Pre-populate demographics from patient record
            $intakeData = [
                'patient_id' => $patient->id,
                'date_of_assessment' => $request->input('date_of_assessment') ?? Carbon::now()->toDateString(),
                'status' => $request->input('status', 'draft'),
                'child_name' => $patient->patient_name,
                'dob' => $patient->dob ? $patient->dob->toDateString() : null,
                'gender' => $patient->gender,
                'address' => $patient->address,
                'email' => $patient->email,
                'father_name' => $patient->guardian_name,
                'father_phone' => $patient->phone,
            ];

            $intake = PatientIntake::create($intakeData);

            return ApiResponse::success($intake, 'Intake form created successfully', 201);
        } catch (ValidationException $e) {
            return ApiResponse::error('Validation failed', 422, $e->errors());
        }
    }

    public function update(Request $request, $id)
    {
        $intake = PatientIntake::find($id);

        if (! $intake) {
            return ApiResponse::error('Intake form not found', 404);
        }

        try {
            // Validate basic metadata. Since the intake form is flat, we allow modifying any of the fields.
            $rules = [
                'patient_id' => ['nullable', 'integer', 'exists:patients,id'],
                'date_of_assessment' => ['nullable', 'date'],
                'status' => ['nullable', Rule::in(['draft', 'completed'])],
                'age' => ['nullable', 'integer', 'min:0'],
                'email' => ['nullable', 'email', 'max:150'],
                'natal_mother_age' => ['nullable', 'integer', 'min:0'],
            ];

            $this->validate($request, $rules);

            // Fetch all request inputs except system columns that shouldn't change easily unless needed
            $updateData = $request->except(['id', 'created_at', 'updated_at', 'pedigree_data']);

            // Eloquent automatically handles JSON serialization because of model casting
            $intake->update($updateData);

            if ($request->has('pedigree_data')) {
                $intake->pedigree()->updateOrCreate(
                    ['patient_intake_id' => $intake->id],
                    ['family_data' => $request->input('pedigree_data')]
                );
            }

            return ApiResponse::success($intake->load('pedigree'), 'Intake form updated successfully');
        } catch (ValidationException $e) {
            return ApiResponse::error('Validation failed', 422, $e->errors());
        }
    }

    public function destroy($id)
    {
        $intake = PatientIntake::find($id);

        if (! $intake) {
            return ApiResponse::error('Intake form not found', 404);
        }

        $intake->delete();

        return ApiResponse::success(null, 'Intake form deleted successfully');
    }

    /**
     * Whether the paragraph report (versions 2 and 3) is already saved for the
     * current form data. ready=true → instant download; false → OpenAI writes it (~40s).
     */
    public function pdfStatus($id)
    {
        $intake = PatientIntake::with(['patient'])->find($id);

        if (! $intake) {
            return ApiResponse::error('Intake form not found', 404);
        }

        $ready = (new \App\Services\IntakeNarrativePdfService($intake))->isReady();

        return ApiResponse::success(['paragraph_ready' => $ready]);
    }

    public function downloadPdf(Request $request, $id)
    {
        $intake = PatientIntake::with(['patient'])->find($id);
        $version   = (string) $request->input('version', 'form');
        $fillable  = $version === 'fillable';                   // Version 3: paragraph + blank lines
        $paragraph = $version === 'paragraph' || $fillable;     // Version 2: paragraph

        if (! $intake) {
            return ApiResponse::error('Intake form not found', 404);
        }

        try {
            $options = new \Dompdf\Options();
            $options->set('isHtml5ParserEnabled', true);
            $options->set('isRemoteEnabled', true);
            $options->set('isPhpEnabled', false);
            $options->set('defaultFont', 'DejaVu Sans');

            $dompdf = new \Dompdf\Dompdf($options);

            $logoData = '';
            $logoPath = public_path('logo.png');
            if (file_exists($logoPath)) {
                $logoData = 'data:image/png;base64,' . base64_encode(file_get_contents($logoPath));
            }

            if ($paragraph) {
                // Paragraph version: OpenAI rewrites the filled form data as narrative text
                @set_time_limit(300);
                $pdfService = new \App\Services\IntakeNarrativePdfService($intake, $logoData);
                $html = $pdfService->buildHtml((bool) $request->input('refresh', false), $fillable);
            } else {
                // Use pure-PHP HTML builder — avoids Lumen Blade directive issues
                $pdfService = new \App\Services\IntakePdfService($intake, $logoData);
                $html = $pdfService->buildHtml();
            }

            $dompdf->loadHtml($html, 'UTF-8');
            $dompdf->setPaper('A4', 'portrait');
            $dompdf->render();

            if ($paragraph) {
                $footer = 'CONFIDENTIAL • ' . strtoupper($intake->child_name ?? 'PATIENT') . ' • CLINICAL ASSESSMENT';
                $canvas = $dompdf->getCanvas();
                $font = $dompdf->getFontMetrics()->getFont('DejaVu Sans');
                $canvas->page_text(46, $canvas->get_height() - 34, $footer, $font, 7, [0.39, 0.45, 0.55]);
                $canvas->page_text($canvas->get_width() - 90, $canvas->get_height() - 34, 'Page {PAGE_NUM} of {PAGE_COUNT}', $font, 7, [0.39, 0.45, 0.55]);
            }

            $pdfOutput = $dompdf->output();

            $prefix = $fillable ? 'clinical_assessment_fillable_' : ($paragraph ? 'clinical_assessment_' : 'intake_');
            $filename = $prefix . str_replace(' ', '_', $intake->child_name ?? $id) . '_' . date('Ymd') . '.pdf';

            return response($pdfOutput, 200, [
                'Content-Type'                => 'application/pdf',
                'Content-Disposition'         => 'attachment; filename="' . $filename . '"',
                'Access-Control-Expose-Headers' => 'Content-Disposition',
            ]);
        } catch (\Throwable $e) {
            return response()->json(['message' => 'PDF generation failed: ' . $e->getMessage()], 500);
        }
    }
}
