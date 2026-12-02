<?php

namespace App\Http\Controllers;

use App\Models\Doctor;
use App\Models\Patient;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class PatientController extends Controller
{
    /**
     * Display a listing of the patients.
     */
    public function index(Request $request): View
    {
        $query = $this->filteredPatientsQuery($request)
            ->withCount(['appointments', 'invoices', 'dentalCharts'])
            ->latest();

        $patients = $query->paginate(15)->withQueryString();
        $totalPatientsCount = Patient::count();
        $allergiesCount = Patient::whereNotNull('allergies')->where('allergies', '!=', '')->count();

        return view('clinic.patients.index', compact('patients', 'totalPatientsCount', 'allergiesCount'));
    }

    /**
     * Export filtered patients (including phone numbers) as an Excel-compatible UTF-8 CSV file.
     */
    public function export(Request $request): StreamedResponse
    {
        $query = $this->filteredPatientsQuery($request)->latest();
        $fileName = 'patients-'.now()->format('Y-m-d_His').'.csv';

        return response()->streamDownload(function () use ($query): void {
            $handle = fopen('php://output', 'w');

            // Add UTF-8 BOM so Microsoft Excel renders Arabic characters properly.
            fwrite($handle, "\xEF\xBB\xBF");

            fputcsv($handle, [
                'رقم الملف',
                'اسم المريض',
                'رقم الجوال',
                'البريد الإلكتروني',
                'الجنس',
                'رقم الهوية',
                'تاريخ التسجيل',
            ]);

            foreach ($query->cursor() as $patient) {
                fputcsv($handle, [
                    $this->sanitizeCsvCell($patient->file_number),
                    $this->sanitizeCsvCell($patient->name),
                    $this->sanitizeCsvCell($patient->phone),
                    $this->sanitizeCsvCell($patient->email ?? ''),
                    $patient->gender === 'male' ? 'ذكر' : 'أنثى',
                    $this->sanitizeCsvCell($patient->national_id ?? ''),
                    $patient->created_at?->format('Y-m-d') ?? '',
                ]);
            }

            fclose($handle);
        }, $fileName, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    /**
     * Return unique phone numbers for filtered patients to support one-click clipboard copy.
     */
    public function phones(Request $request): JsonResponse
    {
        $phones = $this->filteredPatientsQuery($request)
            ->whereNotNull('phone')
            ->where('phone', '!=', '')
            ->latest()
            ->pluck('phone')
            ->map(fn (string $phone): string => trim($phone))
            ->filter()
            ->unique()
            ->values();

        return response()->json([
            'count' => $phones->count(),
            'phones' => $phones,
        ]);
    }

    /**
     * Build the base filtered query shared across listing, CSV export, and phone copy.
     *
     * @return Builder<Patient>
     */
    protected function filteredPatientsQuery(Request $request): Builder
    {
        $query = Patient::query();

        if ($request->filled('search')) {
            $search = $request->input('search');
            $query->where(function (Builder $q) use ($search): void {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('phone', 'like', "%{$search}%")
                    ->orWhere('file_number', 'like', "%{$search}%")
                    ->orWhere('national_id', 'like', "%{$search}%");
            });
        }

        if ($request->filled('gender')) {
            $query->where('gender', $request->input('gender'));
        }

        return $query;
    }

    /**
     * Neutralize spreadsheet formula prefixes while keeping valid international phone numbers intact.
     */
    protected function sanitizeCsvCell(?string $value): string
    {
        $value = (string) $value;

        if ($value === '') {
            return '';
        }

        if (preg_match('/^\+[\d\s\-()]+$/', $value) === 1) {
            return $value;
        }

        if (in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            return "'".$value;
        }

        return $value;
    }

    /**
     * Store a newly created patient in storage.
     */
    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'phone' => 'required|string|max:30',
            'email' => 'nullable|email|max:255',
            'national_id' => 'nullable|string|max:30',
            'gender' => 'required|in:male,female',
            'date_of_birth' => 'nullable|date',
            'medical_history' => 'nullable|string',
            'allergies' => 'nullable|string',
            'chronic_diseases' => 'nullable|string',
        ]);

        // Generate unique file number
        $lastId = (Patient::max('id') ?? 1000) + 1;
        $validated['file_number'] = 'PT-'.$lastId;

        $patient = Patient::create($validated);

        return redirect()->route('clinic.patients.show', $patient)
            ->with('success', 'تم تسجيل ملف المريض بنجاح.');
    }

    /**
     * Display the specified patient's full EMR profile.
     */
    public function show(Patient $patient): View
    {
        $patient->load([
            'dentalCharts',
            'appointments.doctor',
            'labOrders.doctor',
            'invoices.doctor',
        ]);

        $doctors = Doctor::where('is_active', true)->get();

        // Map existing dental conditions by tooth number (FDI 11..48)
        $patientToothConditions = [];
        foreach ($patient->dentalCharts as $chart) {
            $patientToothConditions[$chart->tooth_number] = $chart->condition;
        }

        $totalInvoiced = $patient->invoices->sum('total');
        $totalPaid = $patient->invoices->sum('paid_amount');
        $totalRemaining = $patient->invoices->sum('remaining_amount');

        return view('clinic.patients.show', compact(
            'patient',
            'doctors',
            'patientToothConditions',
            'totalInvoiced',
            'totalPaid',
            'totalRemaining'
        ));
    }

    /**
     * Update the specified patient in storage.
     */
    public function update(Request $request, Patient $patient): RedirectResponse
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'phone' => 'required|string|max:30',
            'email' => 'nullable|email|max:255',
            'national_id' => 'nullable|string|max:30',
            'gender' => 'required|in:male,female',
            'date_of_birth' => 'nullable|date',
            'medical_history' => 'nullable|string',
            'allergies' => 'nullable|string',
            'chronic_diseases' => 'nullable|string',
        ]);

        $patient->update($validated);

        return back()->with('success', 'تم تحديث بيانات ملف المريض بنجاح.');
    }

    /**
     * Live search for Topbar auto-suggest.
     */
    public function search(Request $request): JsonResponse
    {
        $query = $request->input('q');
        if (! $query || strlen($query) < 2) {
            return response()->json([]);
        }

        $patients = Patient::where('name', 'like', "%{$query}%")
            ->orWhere('phone', 'like', "%{$query}%")
            ->orWhere('file_number', 'like', "%{$query}%")
            ->take(8)
            ->get(['id', 'file_number', 'name', 'phone']);

        return response()->json($patients);
    }
}
