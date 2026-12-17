<?php

namespace App\Http\Controllers\Api\V1;

use App\Helpers\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\Inquiry;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class InquiryController extends Controller
{
    private const ALLOWED_STATUSES = ['new', 'follow_up', 'converted', 'closed'];

    private const FILLABLE_FIELDS = [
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
    ];

    /**
     * Build validation rules for creating or updating an inquiry.
     */
    private function validationRules(bool $isUpdate = false): array
    {
        $requiredOrSometimes = $isUpdate ? ['sometimes', 'required'] : ['required'];

        return [
            'patient_name' => [...$requiredOrSometimes, 'string', 'max:150'],
            'guardian_name' => ['nullable', 'string', 'max:150'],
            'phone' => [...$requiredOrSometimes, 'string', 'max:20'],
            'email' => ['nullable', 'email', 'max:150'],
            'dob' => ['nullable', 'date'],
            'joining_date' => ['nullable', 'date'],
            'gender' => [...$requiredOrSometimes, Rule::in(['male', 'female', 'other'])],
            'address' => ['nullable', 'string'],
            'notes' => ['nullable', 'string'],
            'status' => ['nullable', Rule::in(self::ALLOWED_STATUSES)],
            'referred_by' => ['nullable', 'string', 'max:255'],
            'referral_percentage' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'schedule_type' => ['nullable', 'string', 'max:50'],
            'selected_days' => ['nullable', 'array'],
            'selected_days.*' => ['string', Rule::in(['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'])],
            'converted_patient_id' => ['nullable', 'integer', 'exists:patients,id'],
        ];
    }

    public function index(Request $request)
    {
        $perPage = (int) ($request->input('per_page', 15));
        $perPage = max(1, min(100, $perPage));

        $query = Inquiry::query()
            ->with(['convertedPatient:id,patient_name', 'creator:id,name']);

        if ($search = trim((string) $request->input('search', ''))) {
            $query->where(function ($q) use ($search) {
                $q->where('patient_name', 'like', "%{$search}%")
                    ->orWhere('guardian_name', 'like', "%{$search}%")
                    ->orWhere('phone', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%")
                    ->orWhere('referred_by', 'like', "%{$search}%");
            });
        }

        if ($request->filled('status')) {
            $raw = $request->input('status');
            $statuses = is_array($raw)
                ? $raw
                : array_filter(array_map('trim', explode(',', (string) $raw)));
            $statuses = array_values(array_intersect($statuses, self::ALLOWED_STATUSES));
            if (count($statuses) > 0) {
                $query->whereIn('status', $statuses);
            }
        }

        $sortBy = (string) $request->input('sort_by', 'id');
        $sortDir = strtolower((string) $request->input('sort_dir', 'desc')) === 'asc' ? 'asc' : 'desc';
        $allowedSort = ['id', 'patient_name', 'phone', 'joining_date', 'status', 'created_at'];
        if (! in_array($sortBy, $allowedSort, true)) {
            $sortBy = 'id';
        }
        $query->orderBy($sortBy, $sortDir);

        $extraMeta = [];
        if ($request->boolean('include_stats')) {
            $extraMeta['stats'] = [
                'total' => Inquiry::query()->count(),
                'new' => Inquiry::query()->where('status', 'new')->count(),
                'follow_up' => Inquiry::query()->where('status', 'follow_up')->count(),
                'converted' => Inquiry::query()->where('status', 'converted')->count(),
                'closed' => Inquiry::query()->where('status', 'closed')->count(),
                'new_this_month' => Inquiry::query()
                    ->whereYear('created_at', Carbon::now()->year)
                    ->whereMonth('created_at', Carbon::now()->month)
                    ->count(),
            ];
        }

        return ApiResponse::paginate($query->paginate($perPage), 'OK', $extraMeta);
    }

    public function store(Request $request)
    {
        try {
            $this->validate($request, $this->validationRules(false));

            $data = $request->only(self::FILLABLE_FIELDS);
            $data['status'] = $data['status'] ?? 'new';
            $data['joining_date'] = $data['joining_date'] ?? Carbon::now()->toDateString();
            $data['created_by'] = Auth::id();

            $inquiry = Inquiry::create($data);
            $inquiry->load(['convertedPatient:id,patient_name', 'creator:id,name']);

            return ApiResponse::success($inquiry, 'Inquiry created', 201);
        } catch (ValidationException $e) {
            return ApiResponse::error('Validation failed', 422, $e->errors());
        }
    }

    public function show($id)
    {
        $inquiry = Inquiry::with(['convertedPatient:id,patient_name', 'creator:id,name'])->find($id);
        if (! $inquiry) {
            return ApiResponse::error('Inquiry not found', 404);
        }

        return ApiResponse::success($inquiry, 'OK');
    }

    public function update(Request $request, $id)
    {
        $inquiry = Inquiry::find($id);
        if (! $inquiry) {
            return ApiResponse::error('Inquiry not found', 404);
        }

        try {
            $this->validate($request, $this->validationRules(true));

            $inquiry->fill($request->only(self::FILLABLE_FIELDS));
            $inquiry->save();
            $inquiry->load(['convertedPatient:id,patient_name', 'creator:id,name']);

            return ApiResponse::success($inquiry, 'Inquiry updated');
        } catch (ValidationException $e) {
            return ApiResponse::error('Validation failed', 422, $e->errors());
        }
    }

    public function destroy($id)
    {
        $inquiry = Inquiry::find($id);
        if (! $inquiry) {
            return ApiResponse::error('Inquiry not found', 404);
        }

        $inquiry->delete();

        return ApiResponse::success(null, 'Inquiry deleted');
    }
}
