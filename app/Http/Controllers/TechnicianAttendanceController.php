<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreAttendanceRequest;
use App\Http\Requests\StoreManualAttendanceRequest;
use App\Http\Requests\UpdateAttendanceRequest;
use App\Http\Requests\UpdateManualAttendanceRequest;
use App\Jobs\Attendance\SendClockInNotificationJob;
use App\Jobs\Attendance\SendClockOutNotificationJob;
use App\Jobs\Attendance\SendKioskClockInNotificationJob;
use App\Jobs\Attendance\SendKioskClockOutNotificationJob;
use App\Jobs\Attendance\SendManualAttendanceNotificationJob;
use App\Models\LeaveRequest;
use App\Models\SalaryAdjustment;
use App\Models\Setting;
use App\Models\Role;
use App\Models\TechnicianAttendance;
use App\Models\Transaction;
use App\Models\User;
use App\Services\AttendanceExportService;
use App\Services\AttendanceNotificationService;
use App\Services\AttendancePayrollService;
use App\Services\AttendanceService;
use App\Services\DsBillingAttendancePullService;
use App\Traits\HasAttendanceFilters;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

class TechnicianAttendanceController extends Controller implements HasMiddleware
{
    use HasAttendanceFilters;

    public function __construct(
        private readonly AttendanceService $attendanceService,
        private readonly AttendancePayrollService $payrollService,
        private readonly AttendanceNotificationService $notificationService,
        private readonly AttendanceExportService $exportService,
    ) {
    }

    protected function canViewAllAttendanceData(): bool
    {
        return $this->attendanceService->canViewAllAttendanceData(Auth::user());
    }

    protected function isAdminOrHrdManager(): bool
    {
        return $this->attendanceService->isAdminOrHrdManager(Auth::user());
    }

    protected function isUserCoordinator(?\App\Models\User $user): bool
    {
        return $this->attendanceService->isUserCoordinator($user);
    }

    protected function isAttendanceEligibleUser(?\App\Models\User $user): bool
    {
        return $this->attendanceService->isAttendanceEligibleUser($user);
    }

    protected function isUserOffOnDate(\App\Models\User $user, string $dateStr): bool
    {
        return $this->attendanceService->isUserOffOnDate($user, $dateStr);
    }

    /**
     * Query dasar untuk mengambil akun staf/karyawan yang wajib absen.
     * Menggunakan master data Employee (is_attendance_required = true) sebagai single source of truth.
     */
    protected function getTechniciansBaseQuery(?string $category = null)
    {
        $query = User::query()
            ->where('is_active', true)
            ->whereHas('role', function ($q) {
                $q->whereNotIn('name', [
                    'customer', 'pelanggan', 'partner', 'mitra', 'reseller',
                ]);
            })
            ->where(function ($query) {
                // Karyawan aktif yang ditandai wajib absensi
                $query->whereHas('employee', function ($eq) {
                    $eq->where('is_attendance_required', true)
                       ->whereNotIn('employment_status', ['Pendaftar', 'Keluar', 'Resign']);
                })
                // Fallback untuk akun tanpa record employee
                ->orWhere(function ($fallback) {
                    $fallback->doesntHave('employee')
                        ->whereHas('role', function ($q) {
                            $q->whereIn('name', [
                                'field-technician', 'technician',
                                'wash-operator', 'karyawan-wash',
                                'wash-cashier', 'kasir-wash',
                                'atk-cashier', 'kasir-atk',
                                'warehouse-staff', 'staff-gudang', 'staff',
                            ]);
                        });
                });
            })
            ->with(['role', 'employee'])
            ->orderBy('name');

        if ($category === 'technician') {
            $query->where(function ($q) {
                $q->whereHas('role', fn ($rq) => $rq->whereIn('name', ['field-technician', 'technician']))
                    ->orWhere('job_title', 'like', '%Teknisi%')
                    ->orWhereHas('employee', fn ($eq) => $eq->where('position', 'like', '%Teknisi%')->orWhere('department', 'like', '%Teknis%'));
            });
        } elseif ($category === 'wash') {
            $query->where(function ($q) {
                $q->whereHas('role', fn ($rq) => $rq->whereIn('name', ['wash-operator', 'karyawan-wash', 'wash-cashier', 'kasir-wash']))
                    ->orWhere('job_title', 'like', '%Wash%')
                    ->orWhere('job_title', 'like', '%Cuci%')
                    ->orWhereHas('employee', fn ($eq) => $eq->where('position', 'like', '%Wash%')->orWhere('position', 'like', '%Cuci%')->orWhere('department', 'like', '%Wash%'));
            });
        } elseif ($category === 'atk') {
            $query->where(function ($q) {
                $q->whereHas('role', fn ($rq) => $rq->whereIn('name', ['atk-cashier', 'kasir-atk']))
                    ->orWhere('job_title', 'like', '%ATK%')
                    ->orWhereHas('employee', fn ($eq) => $eq->where('position', 'like', '%ATK%')->orWhere('department', 'like', '%ATK%'));
            });
        }

        return $query;
    }

    public static function middleware(): array
    {
        return [
            new Middleware('permission:attendance.view', only: ['index', 'daily', 'exportExcel', 'payslip']),
            new Middleware('permission:attendance.create', only: ['kiosk', 'kioskScan', 'pullDsBilling', 'dsBillingEmployees']),
            new Middleware('permission:attendance.edit', only: ['edit']),
            new Middleware('permission:attendance.delete', only: ['destroy', 'bulkDestroy']),
        ];
    }

    public function daily(Request $request)
    {
        $user = Auth::user();
        if ($this->attendanceService->isUserCoordinator($user)) {
            abort(403, 'Anda tidak diizinkan mengakses halaman ini.');
        }

        $month = $request->query('month');
        if ($month) {
            $startDate = Carbon::parse($month)->startOfMonth()->toDateString();
            $endDate = Carbon::parse($month)->endOfMonth()->toDateString();
        } else {
            $startDate = $request->query('start_date', date('Y-m-d'));
            $endDate = $request->query('end_date', date('Y-m-d'));
        }
        $status = (string) $request->query('status', '');
        $search = (string) $request->query('search', '');
        $category = (string) $request->query('category', '');

        if (Carbon::parse($startDate)->gt(Carbon::parse($endDate))) {
            [$startDate, $endDate] = [$endDate, $startDate];
        }

        $usersQuery = $this->getTechniciansBaseQuery($category);

        if (!$this->attendanceService->canViewAllAttendanceData($user)) {
            $usersQuery->where('id', Auth::id());
        }

        if ($search) {
            $usersQuery->where(function ($q) use ($search) {
                $q->where('name', 'LIKE', "%{$search}%")
                    ->orWhere('username', 'LIKE', "%{$search}%")
                    ->orWhere('email', 'LIKE', "%{$search}%");

                $searchLower = strtolower(trim($search));
                if (str_contains($searchLower, 'bombom')) {
                    $q->orWhere('name', 'like', '%fajar%');
                }
                if (str_contains($searchLower, 'fajar')) {
                    $q->orWhere('name', 'like', '%bombom%');
                }
                if (str_contains($searchLower, 'rifki') || str_contains($searchLower, 'rifky') || str_contains($searchLower, 'ripky')) {
                    $q->orWhere('name', 'like', '%ripky%')
                      ->orWhere('name', 'like', '%rifki%')
                      ->orWhere('name', 'like', '%rifky%');
                }
                if (str_contains($searchLower, 'gundul') || str_contains($searchLower, 'irfan') || str_contains($searchLower, 'irpan')) {
                    $q->orWhere('name', 'like', '%irpan%')
                      ->orWhere('name', 'like', '%gundul%');
                }
            });
        }

        $users = $usersQuery->get();

        $attendancesQuery = TechnicianAttendance::whereBetween('clock_in', [$startDate . ' 00:00:00', $endDate . ' 23:59:59'])
            ->orWhereBetween('work_date', [$startDate, $endDate])
            ->with(['user.employee', 'user.role']);

        $allAttendances = $attendancesQuery->get();

        $attendancesByDate = $allAttendances
            ->groupBy(fn($a) => $a->work_date?->toDateString() ?? $a->clock_in?->toDateString())
            ->map(fn($items) => $items->keyBy('user_id'));

        $dates = [];
        $current = Carbon::parse($startDate);
        $end = Carbon::parse($endDate);
        while ($current->lte($end)) {
            $dates[] = $current->toDateString();
            $current->addDay();
        }

        // Pre-calculate isOff for all users and dates for the view
        $isOffByUserAndDate = [];
        foreach ($users as $usr) {
            foreach ($dates as $date) {
                $isOffByUserAndDate[$usr->id][$date] = $this->attendanceService->isUserOffOnDate($usr, $date);
            }
        }

        return view('technicians.attendance.daily', compact(
            'users', 'attendancesByDate', 'dates', 'startDate', 'endDate', 'status', 'search', 'category', 'isOffByUserAndDate'
        ));
    }

    public function index(Request $request)
    {
        $user = Auth::user();
        if ($this->attendanceService->isUserCoordinator($user)) {
            abort(403, 'Anda tidak diizinkan mengakses halaman ini.');
        }

        $hasCustomDateFilter = ($request->filled('start_date') && $request->filled('end_date'))
            || $request->filled('date')
            || $request->filled('month');

        if (! $hasCustomDateFilter && $request->query('all') !== '1') {
            $month = now()->format('Y-m');
            $request->merge(['month' => $month]);
        } else {
            $month = (string) $request->query('month', '');
        }

        $query = $this->getFilteredAttendanceQuery($request);
        $statsQuery = clone $query;
        $allAttendances = $statsQuery->get();

        $stats = [
            'present' => $allAttendances->whereIn('status', ['present', 'late'])->count(),
            'late' => $allAttendances->where('status', 'late')->count(),
            'leave' => $allAttendances->where('status', 'leave')->count(),
            'permit' => $allAttendances->where('status', 'permit')->count(),
            'sick' => $allAttendances->where('status', 'sick')->count(),
            'alpha' => $allAttendances->where('status', 'alpha')->count(),
            'total_days' => $allAttendances->count(),
        ];

        $attendances = $query->latest('clock_in')->customPaginate()->withQueryString();

        $techniciansQuery = $this->getTechniciansBaseQuery();

        if (!$this->attendanceService->canViewAllAttendanceData($user)) {
            $techniciansQuery->where('id', Auth::id());
        }

        $technicians = $techniciansQuery->get();
        $status = (string) $request->query('status', '');
        $search = (string) $request->query('search', '');
        $user_id = (string) $request->query('user_id', '');
        $date = (string) $request->query('date', '');
        $start_date = (string) $request->query('start_date', '');
        $end_date = (string) $request->query('end_date', '');

        // Determine human-readable period label
        if ($request->filled('start_date') && $request->filled('end_date')) {
            $periodLabel = Carbon::parse($start_date)->translatedFormat('d M Y') . ' - ' . Carbon::parse($end_date)->translatedFormat('d M Y');
        } elseif ($request->filled('date')) {
            $periodLabel = Carbon::parse($date)->translatedFormat('d F Y');
        } elseif ($month) {
            $periodLabel = Carbon::parse($month)->translatedFormat('F Y');
        } else {
            $periodLabel = __('Semua Periode');
        }

        return view('technicians.attendance.index', compact(
            'attendances', 'technicians', 'stats', 'status', 'search', 'user_id', 'date', 'start_date', 'end_date', 'month', 'periodLabel'
        ));
    }

    public function payslip(Request $request)
    {
        $user = Auth::user();
        if ($this->attendanceService->isUserCoordinator($user)) {
            abort(403, 'Anda tidak diizinkan mengakses halaman ini.');
        }

        $hasCustomDateFilter = ($request->filled('start_date') && $request->filled('end_date'))
            || $request->filled('date')
            || $request->filled('month');

        if (! $hasCustomDateFilter && $request->query('all') !== '1') {
            $month = now()->format('Y-m');
            $request->merge(['month' => $month]);
        } else {
            $month = (string) $request->query('month', '');
        }

        $techniciansQuery = $this->getTechniciansBaseQuery();

        if (!$this->attendanceService->canViewAllAttendanceData($user)) {
            $techniciansQuery->where('id', Auth::id());
        }

        $technicians = $techniciansQuery->get();

        $attendances = $this->getFilteredAttendanceQuery($request)->oldest('clock_in')->get();
        $allAdjustments = $this->getFilteredAdjustmentsQuery($request)->get()->groupBy('user_id');

        $summary = $this->payrollService->calculateAttendanceSummary($attendances, $allAdjustments, $request);
        $status = (string) $request->query('status', '');
        $search = (string) $request->query('search', '');
        $user_id = (string) $request->query('user_id', '');
        $date = (string) $request->query('date', '');
        $start_date = (string) $request->query('start_date', '');
        $end_date = (string) $request->query('end_date', '');

        return view('technicians.attendance.payslip', compact('summary', 'request', 'technicians', 'status', 'search', 'user_id', 'date', 'start_date', 'end_date', 'month'));
    }

    public function exportExcel(Request $request)
    {
        $user = Auth::user();
        if ($this->attendanceService->isUserCoordinator($user)) {
            abort(403, 'Anda tidak diizinkan mengakses halaman ini.');
        }

        $hasCustomDateFilter = ($request->filled('start_date') && $request->filled('end_date'))
            || $request->filled('date')
            || $request->filled('month');

        if (! $hasCustomDateFilter && $request->query('all') !== '1') {
            $request->merge(['month' => now()->format('Y-m')]);
        }

        if ($request->query('scope') === 'daily') {
            $month = $request->query('month');
            if ($month) {
                $startDate = Carbon::parse($month)->startOfMonth();
                $endDate = Carbon::parse($month)->endOfMonth();
            } else {
                $startDate = $request->query('start_date', date('Y-m-d'));
                $endDate = $request->query('end_date', date('Y-m-d'));
            }

            if (Carbon::parse($startDate)->gt(Carbon::parse($endDate))) {
                [$startDate, $endDate] = [$endDate, $startDate];
            }

            $category = (string) $request->query('category', '');
            $usersQuery = $this->getTechniciansBaseQuery($category);
                
            if (!$this->attendanceService->canViewAllAttendanceData($user)) {
                $usersQuery->where('id', Auth::id());
            }
            $users = $usersQuery->get();

            $attendancesQuery = TechnicianAttendance::whereBetween('clock_in', [$startDate . ' 00:00:00', $endDate . ' 23:59:59'])
                ->orWhereBetween('work_date', [$startDate, $endDate])
                ->with('user');

            $allAttendances = $attendancesQuery->get();
            $attendancesByDate = $allAttendances
                ->groupBy(fn($a) => $a->work_date?->toDateString() ?? $a->clock_in?->toDateString())
                ->map(fn($items) => $items->keyBy('user_id'));

            $dates = [];
            $current = Carbon::parse($startDate);
            $end = Carbon::parse($endDate);
            while ($current->lte($end)) {
                $dates[] = $current->toDateString();
                $current->addDay();
            }

            return response()->streamDownload(
                $this->exportService->exportDailyToXlsx($users, $attendancesByDate, $dates, $startDate, $endDate),
                'rincian_kehadiran_harian_' . now()->format('Y-m-d_His') . '.xlsx'
            );
        }

        $attendances = $this->getFilteredAttendanceQuery($request)->oldest('clock_in')->get();

        if ($request->query('download') === 'details') {
            return response()->streamDownload(
                $this->exportService->exportDetailsToXlsx($attendances),
                'rincian_kehadiran_' . now()->format('Y-m-d_His') . '.xlsx'
            );
        }

        $allAdjustments = $this->getFilteredAdjustmentsQuery($request)->get()->groupBy('user_id');
        $summary = $this->payrollService->calculateAttendanceSummary($attendances, $allAdjustments, $request);

        return response()->streamDownload(
            $this->exportService->exportSummaryToXlsx($summary),
            'rekap_teknisi_' . now()->format('Y-m-d_His') . '.xlsx'
        );
    }

    public function recapToFinance(Request $request)
    {
        $user = Auth::user();
        if (!$this->attendanceService->isAdminOrHrdManager($user)) {
            abort(403, 'Unauthorized');
        }

        $hasCustomDateFilter = ($request->filled('start_date') && $request->filled('end_date'))
            || $request->filled('date')
            || $request->filled('month');

        if (! $hasCustomDateFilter && $request->query('all') !== '1') {
            $request->merge(['month' => now()->format('Y-m')]);
        }

        $attendances = $this->getFilteredAttendanceQuery($request)->oldest('clock_in')->get();
        $pendingAdjustments = $this->getFilteredAdjustmentsQuery($request, 'pending')->get();
        $allAdjustments = $pendingAdjustments->groupBy('user_id');

        $summary = $this->payrollService->calculateAttendanceSummary($attendances, $allAdjustments, $request);

        if ($summary->isEmpty() && $pendingAdjustments->isEmpty()) {
            return back()->with('error', __('No attendance records or pending adjustments found for the selected period.'));
        }

        $totalAmount = $summary->sum('total_salary');

        if ($totalAmount <= 0) {
            return back()->with('error', __('Total salary amount is zero or negative. No transaction created.'));
        }

        $period = '';
        if ($request->filled('start_date') && $request->filled('end_date')) {
            $period = Carbon::parse($request->start_date)->translatedFormat('d F Y') . ' - ' . Carbon::parse($request->end_date)->translatedFormat('d F Y');
        } elseif ($request->filled('month')) {
            $period = Carbon::parse($request->month)->translatedFormat('F Y');
        } elseif ($request->filled('date')) {
            $period = Carbon::parse($request->date)->translatedFormat('d F Y');
        } else {
            $period = __('All Time');
        }

        $description = "Pembayaran Gaji Teknisi Periode {$period}";
        if ($request->filled('user_id')) {
            $targetUser = \App\Models\User::find($request->user_id);
            if ($targetUser) {
                $description .= ' - ' . $targetUser->name;
            }
        }

        $transaction = \App\Models\Transaction::create([
            'user_id' => Auth::id(),
            'type' => 'expense',
            'category' => 'Salary',
            'amount' => $totalAmount,
            'description' => $description,
            'transaction_date' => now(),
        ]);

        // 1. Update pending adjustments to processed
        if ($pendingAdjustments->isNotEmpty()) {
            \App\Models\SalaryAdjustment::whereIn('id', $pendingAdjustments->pluck('id'))->update(['status' => 'processed']);
        }

        // 2. Mark wash commissions as paid
        foreach ($summary as $item) {
            if (!empty($item['wash_employee_id']) && ($item['wash_commission'] ?? 0) > 0) {
                $commQuery = \App\Models\WashCommissionEarning::where('wash_employee_id', $item['wash_employee_id'])
                    ->where('status', \App\Models\WashCommissionEarning::STATUS_EARNED);
                if ($request->filled('start_date') && $request->filled('end_date')) {
                    $commQuery->whereBetween('created_at', [
                        Carbon::parse($request->start_date)->startOfDay(),
                        Carbon::parse($request->end_date)->endOfDay(),
                    ]);
                } elseif ($request->filled('month')) {
                    $m = Carbon::parse($request->month);
                    $commQuery->whereBetween('created_at', [$m->copy()->startOfMonth(), $m->copy()->endOfMonth()]);
                } elseif ($request->filled('date')) {
                    $commQuery->whereDate('created_at', $request->date);
                }
                $commQuery->update([
                    'status' => \App\Models\WashCommissionEarning::STATUS_PAID,
                    'paid_at' => now(),
                    'paid_reference_type' => \App\Models\Transaction::class,
                    'paid_reference_id' => $transaction->id,
                ]);
            }
        }

        // 3. Post Double-Entry Journal to General Ledger
        try {
            $salaryAccId = \App\Models\Account::where('code', '6003')->value('id');
            $commAccId = \App\Models\Account::where('code', '6008')->value('id') ?? $salaryAccId;
            $kasbonAccId = \App\Models\Account::where('code', '1103')->value('id');
            $cashAccId = \App\Models\Account::where('code', '1001')->value('id');

            $sumBaseAndBonus = (float) $summary->sum('total_daily_salary') + (float) $summary->sum('total_bonus');
            $sumLateDeduction = (float) $summary->sum('late_deduction');
            $grossSalaryExpense = max(0, $sumBaseAndBonus - $sumLateDeduction);
            $sumWashCommission = (float) $summary->sum('wash_commission');
            $sumKasbonDeduction = (float) $summary->sum('total_kasbon');

            $lines = [];
            if ($grossSalaryExpense > 0 && $salaryAccId) {
                $lines[] = ['account_id' => $salaryAccId, 'debit' => $grossSalaryExpense, 'credit' => 0, 'unit' => 'MSTORE'];
            }
            if ($sumWashCommission > 0 && $commAccId) {
                $lines[] = ['account_id' => $commAccId, 'debit' => $sumWashCommission, 'credit' => 0, 'unit' => 'WASH'];
            }
            if ($sumKasbonDeduction > 0 && $kasbonAccId) {
                $lines[] = ['account_id' => $kasbonAccId, 'debit' => 0, 'credit' => $sumKasbonDeduction, 'unit' => 'MSTORE'];
            }
            if ($totalAmount > 0 && $cashAccId) {
                $lines[] = ['account_id' => $cashAccId, 'debit' => 0, 'credit' => $totalAmount, 'unit' => 'MSTORE'];
            }

            if (count($lines) >= 2) {
                $poster = app(\App\Services\AccountingPoster::class);
                $poster->post(
                    'PAYROLL-' . $transaction->id . '-' . date('Ymd'),
                    now()->toDateString(),
                    $description,
                    $lines,
                    null,
                    \App\Models\Transaction::class,
                    $transaction->id
                );
            }

            // Deduct cash balance
            $cashModel = \App\Models\Cash::firstOrCreate(['name' => 'Kas Utama'], ['balance' => 0]);
            $cashModel->balance = (float) $cashModel->balance - (float) $totalAmount;
            $cashModel->save();

        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Payroll accounting journal error: ' . $e->getMessage());
        }

        return back()->with('success', __('Salary expense of :amount has been recorded in Finance and posted to Accounting.', ['amount' => number_format($totalAmount, 0, ',', '.')]));
    }

    public function sendNotification(TechnicianAttendance $attendance)
    {
        $user = Auth::user();
        if (!$this->attendanceService->isAdminOrHrdManager($user)) {
            abort(403, 'Unauthorized');
        }

        $targetUser = $attendance->user;
        if (!$targetUser) {
            return back()->with('error', __('User not found.'));
        }

        $result = $this->notificationService->sendSingleAttendanceNotification($user, $targetUser, $attendance);

        if (!$result['sent']) {
            return back()->with('error', __('User does not have a phone number or Telegram Chat ID.'));
        }

        $channelList = implode(' & ', $result['channels']);
        return back()->with('success', __('Notification sent via :channels.', ['channels' => $channelList]));
    }

    /**
     * Ambil daftar karyawan dari dsBilling untuk melengkapi pilihan di modal tarik presensi.
     */
    public function dsBillingEmployees(DsBillingAttendancePullService $pullService)
    {
        $user = Auth::user();
        if (! $this->attendanceService->isAdminOrHrdManager($user)) {
            abort(403, 'Unauthorized');
        }

        return response()->json([
            'success' => true,
            'employees' => $pullService->fetchDsBillingEmployees(),
        ]);
    }

    /**
     * Tarik data absensi teknisi dari dsBilling (mstore.mstore.id) secara manual.
     */
    public function pullDsBilling(Request $request, DsBillingAttendancePullService $pullService)
    {
        $user = Auth::user();
        if (! $this->attendanceService->isAdminOrHrdManager($user)) {
            abort(403, 'Unauthorized');
        }

        $validated = $request->validate([
            'date' => ['nullable', 'date'],
            'start_date' => ['nullable', 'date'],
            'end_date' => ['nullable', 'date'],
            'employee_filter' => ['nullable', 'string', 'max:1000'],
            'user_id' => ['nullable', 'integer', 'exists:users,id'],
            'redirect_to' => ['nullable', 'string', 'in:index,daily'],
        ]);

        $date = $validated['date'] ?? null;
        $startDate = $validated['start_date'] ?? null;
        $endDate = $validated['end_date'] ?? null;

        if ($startDate || $endDate) {
            $startDate = Carbon::parse($startDate ?: $endDate)->toDateString();
            $endDate = Carbon::parse($endDate ?: $startDate)->toDateString();
            if ($startDate > $endDate) {
                [$startDate, $endDate] = [$endDate, $startDate];
            }
            $date = null;
        } else {
            $date = Carbon::parse($date ?: now()->toDateString())->toDateString();
            $startDate = $date;
            $endDate = $date;
        }

        // Resolusi filter karyawan (opsional)
        $employeeFilter = null;
        $redirectUserId = null;
        $redirectSearch = null;
        $rawFilter = trim((string) ($validated['employee_filter'] ?? ''));

        if ($rawFilter === '' && ! empty($validated['user_id'])) {
            $rawFilter = 'user:' . (int) $validated['user_id'];
        }

        if (str_starts_with($rawFilter, 'user:')) {
            $targetUserId = (int) substr($rawFilter, 5);
            $targetUser = User::with('employee')->find($targetUserId);
            if ($targetUser) {
                $displayName = $targetUser->employee?->full_name ?: $targetUser->name;
                $employeeFilter = [
                    'user_id' => $targetUser->id,
                    'name' => $targetUser->name,
                    'full_name' => $targetUser->employee?->full_name,
                    'nik' => $targetUser->employee?->nik,
                    'email' => $targetUser->email ?: $targetUser->employee?->email,
                    'phone' => $targetUser->phone ?: $targetUser->employee?->phone,
                    'display_name' => $displayName,
                ];
                $redirectUserId = $targetUser->id;
                $redirectSearch = $displayName;
            }
        } elseif (str_starts_with($rawFilter, 'dsbilling:')) {
            $encoded = substr($rawFilter, 10);
            $decoded = json_decode((string) base64_decode($encoded, true), true);
            if (is_array($decoded) && (! empty($decoded['name']) || ! empty($decoded['nik']))) {
                $employeeFilter = [
                    'dsbilling_name' => $decoded['name'] ?? null,
                    'nik' => $decoded['nik'] ?? null,
                    'email' => $decoded['email'] ?? null,
                    'phone' => $decoded['phone'] ?? null,
                    'display_name' => $decoded['name'] ?? ($decoded['nik'] ?? 'Karyawan dsBilling'),
                ];
                $redirectSearch = $decoded['name'] ?? null;
            }
        }

        $result = $pullService->pullFromDsBilling($date, $startDate, $endDate, $employeeFilter);

        if (! $result['success']) {
            return back()->with('error', $result['message']);
        }

        if ($redirectUserId === null && count($result['synced_user_ids'] ?? []) === 1) {
            $redirectUserId = $result['synced_user_ids'][0];
        }

        $flashType = ($result['synced_count'] ?? 0) > 0 ? 'success' : 'info';
        $targetView = $validated['redirect_to'] ?? null;
        if (! $targetView) {
            $referer = (string) $request->headers->get('referer', '');
            $targetView = str_contains($referer, '/attendance/daily') ? 'daily' : 'index';
        }

        if ($targetView === 'daily') {
            return redirect()->route('attendance.daily', array_filter([
                'start_date' => $startDate,
                'end_date' => $endDate,
                'search' => $redirectSearch,
            ]))->with($flashType, $result['message']);
        }

        return redirect()->route('attendance.index', array_filter([
            'start_date' => $startDate,
            'end_date' => $endDate,
            'user_id' => $redirectUserId,
        ]))->with($flashType, $result['message']);
    }

    public function storeManual(StoreManualAttendanceRequest $request)
    {
        $user = Auth::user();
        if (!$this->attendanceService->isAdminOrHrdManager($user)) {
            abort(403, 'Unauthorized');
        }

        $validated = $request->validated();

        $exists = TechnicianAttendance::where('user_id', $validated['user_id'])
            ->where(function ($q) use ($validated) {
                $q->whereDate('clock_in', $validated['date'])
                    ->orWhereDate('work_date', $validated['date']);
            })
            ->exists();

        if ($exists) {
            return back()->with('error', __('Attendance record for this user on this date already exists.'));
        }

        $data = [
            'user_id' => $validated['user_id'],
            'work_date' => $validated['date'],
            'status' => $validated['status'],
            'notes' => $validated['notes'],
        ];

        if (!empty($validated['clock_in_create'])) {
            $data['clock_in'] = $validated['date'] . ' ' . $validated['clock_in_create'] . ':00';
        } else {
            $data['clock_in'] = $validated['date'] . ' 08:00:00';
        }

        if (!empty($validated['clock_out_create'])) {
            $data['clock_out'] = $validated['date'] . ' ' . $validated['clock_out_create'] . ':00';
        }

        $attendance = TechnicianAttendance::create($data);

        \App\Models\AuditLog::log(
            'create',
            $attendance,
            [],
            $attendance->toArray(),
            'Menambah absensi manual untuk ' . ($attendance->user?->name ?? 'Unknown User')
        );

        $targetUser = $attendance->user;
        if ($targetUser) {
            SendManualAttendanceNotificationJob::dispatch($targetUser, $attendance, $user)->afterResponse();
        }

        return back()->with('success', __('Manual attendance added successfully.'));
    }

    public function updateManual(UpdateManualAttendanceRequest $request, $id)
    {
        $user = Auth::user();
        if (!$this->attendanceService->isAdminOrHrdManager($user)) {
            abort(403, 'Unauthorized');
        }

        $validated = $request->validated();
        $attendance = TechnicianAttendance::findOrFail($id);
        $oldValues = $attendance->toArray();

        $updateData = [
            'work_date' => $validated['date'],
            'status' => $validated['status'],
            'notes' => $validated['notes'],
        ];

        if (!empty($validated['clock_in'])) {
            $updateData['clock_in'] = $validated['date'] . ' ' . $validated['clock_in'] . ':00';
        }

        if (!empty($validated['clock_out'])) {
            $updateData['clock_out'] = $validated['date'] . ' ' . $validated['clock_out'] . ':00';
        }

        $attendance->update($updateData);

        \App\Models\AuditLog::log(
            'update',
            $attendance,
            $oldValues,
            $attendance->toArray(),
            'Mengedit absensi untuk ' . ($attendance->user?->name ?? 'Unknown User')
        );

        return back()->with('success', __('Attendance updated successfully.'));
    }

    public function create()
    {
        if (!$this->attendanceService->isAttendanceEligibleUser(Auth::user())) {
            return redirect()->route('dashboard')->withErrors([
                'message' => __('Role Anda tidak diizinkan untuk absensi mandiri.'),
            ]);
        }

        $todayAttendance = TechnicianAttendance::where('user_id', Auth::id())
            ->where(function ($q) {
                $q->whereDate('clock_in', today()->toDateString())
                    ->orWhereDate('work_date', today()->toDateString());
            })
            ->first();

        $monthAttendances = TechnicianAttendance::where('user_id', Auth::id())
            ->whereMonth('clock_in', now()->month)
            ->whereYear('clock_in', now()->year)
            ->latest('clock_in')
            ->get();

        $attendanceSummary = [
            'masuk' => $monthAttendances->whereIn('status', ['present', 'late'])->count(),
            'izin' => $monthAttendances->whereIn('status', ['permit', 'leave'])->count(),
            'sakit' => $monthAttendances->where('status', 'sick')->count(),
        ];

        $clockInWindow = $this->attendanceService->resolveClockInWindow(Auth::user());
        $clockInStart = $clockInWindow['start'];
        $clockInEnd = $clockInWindow['end'];
        $clockOutStart = Setting::getValue('attendance_clock_out_start', '20:00');
        $clockOutEnd = Setting::getValue('attendance_clock_out_end', '01:00');
        $leaveQuota = Setting::getValue('technician_leave_quota', 3);
        $faceVerificationEnabled = (string)Setting::getValue('attendance_face_verification_enabled', '0');
        $shiftInfo = $this->attendanceService->resolveTodayShiftInfo(Auth::user());
        $attendanceOfficeLat = (float)Setting::getValue('attendance_office_lat', Setting::getValue('office_latitude', 0));
        $attendanceOfficeLng = (float)Setting::getValue('attendance_office_lng', Setting::getValue('office_longitude', 0));
        $attendanceRadius = (float)Setting::getValue('attendance_radius', Setting::getValue('attendance_max_distance_meters', 100));
        $attendancePhotoRequired = $this->attendanceService->isAttendancePhotoRequired();

        return view('technicians.attendance.create', compact(
            'todayAttendance',
            'clockInStart',
            'clockInEnd',
            'clockOutStart',
            'clockOutEnd',
            'faceVerificationEnabled',
            'attendanceSummary',
            'leaveQuota',
            'shiftInfo',
            'monthAttendances',
            'attendanceOfficeLat',
            'attendanceOfficeLng',
            'attendanceRadius',
            'attendancePhotoRequired'
        ));
    }

    public function kiosk()
    {
        $todayQuery = TechnicianAttendance::with('user')
            ->where(function ($q) {
                $q->whereDate('clock_in', today()->toDateString())
                    ->orWhereDate('work_date', today()->toDateString());
            });

        $todayLogs = (clone $todayQuery)
            ->latest('clock_in')
            ->limit(50)
            ->get();

        $stats = [
            'total_present' => (clone $todayQuery)->whereNotNull('clock_in')->distinct('user_id')->count('user_id'),
            'on_time' => (clone $todayQuery)->where('status', 'present')->distinct('user_id')->count('user_id'),
            'late' => (clone $todayQuery)->where('status', 'late')->distinct('user_id')->count('user_id'),
            'clocked_out' => (clone $todayQuery)->whereNotNull('clock_out')->distinct('user_id')->count('user_id'),
        ];

        return view('technicians.attendance.kiosk', compact('todayLogs', 'stats'));
    }

    public function kioskScan(Request $request)
    {
        $payload = $request->validate([
            'card_code' => ['required', 'string', 'max:255'],
        ]);

        $cardCode = trim((string)$payload['card_code']);
        $user = $this->attendanceService->resolveAttendanceUser($cardCode);

        if (!$user) {
            return response()->json([
                'success' => false,
                'message' => __('ID Card tidak dikenali atau pengguna tidak aktif.'),
            ], 422);
        }

        $todayAttendance = TechnicianAttendance::where('user_id', $user->id)
            ->where(function ($q) {
                $q->whereDate('clock_in', today()->toDateString())
                    ->orWhereDate('work_date', today()->toDateString());
            })
            ->first();

        if ($todayAttendance && $todayAttendance->status === 'alpha') {
            return response()->json([
                'success' => false,
                'message' => __('Anda sudah tercatat sebagai Alpha hari ini. Tidak bisa melakukan clock-in.'),
            ], 422);
        }

        if (!$todayAttendance) {
            $hasLeaveRequest = LeaveRequest::where('user_id', $user->id)
                ->where('status', 'approved')
                ->whereDate('start_date', '<=', today())
                ->whereDate('end_date', '>=', today())
                ->exists();

            if ($hasLeaveRequest) {
                return response()->json([
                    'success' => false,
                    'message' => __('Gagal: :name sedang dalam masa cuti/izin hari ini.', ['name' => $user->name]),
                ], 422);
            }

            $clockInWindow = $this->attendanceService->resolveClockInWindow($user);
            $clockInStart = $clockInWindow['start'];
            $clockInEnd = $clockInWindow['end'];
            $shiftCutoff = $clockInWindow['shift_cutoff'];
            $currentTime = now()->format('H:i');
            if (!$this->attendanceService->isTimeWithinRange($currentTime, $clockInStart, $clockInEnd)) {
                return response()->json([
                    'success' => false,
                    'message' => __('Clock In only allowed between :start - :end WIB.', ['start' => $clockInStart, 'end' => $clockInEnd]),
                ], 422);
            }

            $allowAfterCutoff = (bool)Setting::getValue('attendance_allow_after_cutoff', false);
            if (!$allowAfterCutoff && $this->attendanceService->isPastCutoffTime($shiftCutoff)) {
                return response()->json([
                    'success' => false,
                    'message' => __("Anda tidak bisa melakukan absen sudah melewati batas toleransi absen jam :cutoff WIB. Status kehadiran Anda akan dicatat sebagai Alpha.", ['cutoff' => $shiftCutoff]),
                ], 422);
            }

            $status = $this->attendanceService->determineClockInStatus(
                (string)($clockInWindow['official_start'] ?? $clockInStart),
                (string)($clockInWindow['shift_cutoff'] ?? $clockInEnd)
            );

            $attendance = TechnicianAttendance::create([
                'user_id' => $user->id,
                'work_date' => today()->toDateString(),
                'clock_in' => now(),
                'status' => $status,
                'notes' => 'Kiosk scan ID Card otomatis. Admin: ' . (Auth::user()?->name ?? 'Unknown'),
            ]);

            SendKioskClockInNotificationJob::dispatch($user, $attendance)->afterResponse();

            return response()->json([
                'success' => true,
                'action' => 'clock_in',
                'message' => __('Absen masuk berhasil: :name (:status)', [
                    'name' => $user->name,
                    'status' => strtoupper(__($attendance->status)),
                ]),
                'data' => [
                    'name' => $user->name,
                    'status' => $attendance->status,
                    'time' => $attendance->clock_in?->format('H:i:s') ?? '-',
                ],
            ]);
        }

        if ($todayAttendance->clock_out) {
            return response()->json([
                'success' => false,
                'message' => __(':name sudah absen lengkap (Masuk & Pulang) hari ini.', ['name' => $user->name]),
            ], 422);
        }

        $cooldownMinutes = (int)Setting::getValue('attendance_kiosk_cooldown_minutes', 5);
        $diffInMinutes = $todayAttendance->clock_in?->diffInMinutes(now()) ?? 0;
        if ($diffInMinutes < $cooldownMinutes) {
            return response()->json([
                'success' => false,
                'message' => __('Tunggu :rem menit lagi untuk absen pulang (Cooldown Kiosk).', [
                    'rem' => $cooldownMinutes - $diffInMinutes,
                ]),
            ], 422);
        }

        $todayAttendance->update([
            'clock_out' => now(),
            'notes' => trim(($todayAttendance->notes ?? '') . "\nClock Out Kiosk otomatis oleh " . (Auth::user()?->name ?? 'Unknown')),
        ]);

        SendKioskClockOutNotificationJob::dispatch($user, $todayAttendance)->afterResponse();

        return response()->json([
            'success' => true,
            'action' => 'clock_out',
            'message' => __('Absen pulang berhasil: :name', ['name' => $user->name]),
            'data' => [
                'name' => $user->name,
                'status' => $todayAttendance->status,
                'time' => $todayAttendance->clock_in?->format('H:i:s') ?? '-',
                'clock_out' => $todayAttendance->clock_out?->format('H:i:s') ?? '-',
            ],
        ]);
    }

    public function store(StoreAttendanceRequest $request)
    {
        if (!$this->attendanceService->isAttendanceEligibleUser(Auth::user())) {
            return redirect()->route($this->attendanceService->attendanceRedirectRoute($request))->withErrors([
                'message' => __('Role Anda tidak diizinkan untuk absensi.'),
            ]);
        }

        $lockKey = 'attendance-clock-in-' . Auth::id();
        $lock = Cache::lock($lockKey, 10);

        if (!$lock->get()) {
            return back()->withErrors(['message' => __('Permintaan absensi sedang diproses. Mohon tunggu sebentar.')]);
        }

        try {
            $currentUser = Auth::user();
            $rulesCheck = $this->attendanceService->checkClockInRules($currentUser);
            if ($rulesCheck) {
                return back()->withErrors(['message' => $rulesCheck['error']]);
            }

            $photoMaxKb = $this->attendanceService->resolveAttendancePhotoMaxKb();
            $photoRequired = $this->attendanceService->isAttendancePhotoRequired();
            $photoRule = $photoRequired ? 'required' : 'nullable';

            $request->validate([
                'photo' => $photoRule . '|image|max:' . $photoMaxKb,
                'latitude' => 'nullable',
                'longitude' => 'nullable',
            ], [
                'photo.max' => __('Ukuran foto terlalu besar. Maksimal :max KB.', ['max' => $photoMaxKb]),
                'photo.required' => __('Foto selfie wajib diunggah untuk absensi.'),
            ]);

            if (!$request->latitude || !$request->longitude) {
                if (!$request->hasFile('photo')) {
                    return back()->withErrors(['message' => __('GPS tidak terdeteksi. Silakan ambil foto sebagai bukti kehadiran.')]);
                }
            }

            $deviceFingerprint = $this->attendanceService->resolveAttendanceDeviceFingerprint($request, $currentUser);
            if (!$currentUser?->employee?->attendance_device_hash || (string)$currentUser?->employee?->attendance_device_hash !== $deviceFingerprint) {
                $currentUser?->employee?->forceFill([
                    'attendance_device_hash' => $deviceFingerprint,
                    'attendance_device_locked_at' => now(),
                ])?->save();
            }

            $officeLat = Setting::getValue('attendance_office_lat');
            $officeLng = Setting::getValue('attendance_office_lng');
            $radius = Setting::getValue('attendance_radius', 100);

            if ($officeLat && $officeLng && $request->latitude && $request->longitude) {
                $distance = $this->attendanceService->calculateDistance($request->latitude, $request->longitude, $officeLat, $officeLng);
                if ($distance > $radius) {
                    return back()->withErrors(['message' => __('You are too far from the office. Distance: :dist m. Max: :max m.', ['dist' => round($distance), 'max' => $radius])]);
                }
            }

            $path = $request->hasFile('photo')
                ? $request->file('photo')->store('attendance-photos', 'public')
                : null;

            $clockInWindow = $this->attendanceService->resolveClockInWindow($currentUser);
            $attendance = TechnicianAttendance::create([
                'user_id' => Auth::id(),
                'work_date' => today()->toDateString(),
                'clock_in' => now(),
                'photo_clock_in' => $path,
                'lat_clock_in' => $request->latitude ?: null,
                'lng_clock_in' => $request->longitude ?: null,
                'device_fingerprint_clock_in' => $deviceFingerprint,
                'ip_clock_in' => (string)($request->ip() ?? ''),
                'user_agent_clock_in' => mb_substr((string)$request->userAgent(), 0, 255),
                'status' => $this->attendanceService->determineClockInStatus(
                    (string)($clockInWindow['official_start'] ?? $clockInWindow['start']),
                    (string)($clockInWindow['shift_cutoff'] ?? $clockInWindow['end'])
                ),
                'notes' => $request->notes,
            ]);

            \App\Models\AuditLog::log(
                'clock_in',
                $attendance,
                [],
                $attendance->toArray(),
                'Check-in absensi untuk ' . (Auth::user()?->name ?? 'Unknown')
            );

            if ($currentUser) {
                SendClockInNotificationJob::dispatch($currentUser, $attendance)->afterResponse();
            }

            return redirect()->route($this->attendanceService->attendanceRedirectRoute($request))->with('success', __('Clock In successful!'));
        } catch (\Illuminate\Validation\ValidationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            Log::error('Attendance Store Fatal Error', [
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
                'trace' => $e->getTraceAsString(),
                'user_id' => Auth::id(),
            ]);
            return back()->withErrors(['message' => __('Terjadi kesalahan saat memproses absensi: ') . $e->getMessage()]);
        } finally {
            optional($lock)->release();
        }
    }

    public function update(UpdateAttendanceRequest $request, $id)
    {
        if (!$this->attendanceService->isAttendanceEligibleUser(Auth::user())) {
            return redirect()->route($this->attendanceService->attendanceRedirectRoute($request))->withErrors([
                'message' => __('Role Anda tidak diizinkan untuk absensi.'),
            ]);
        }

        try {
            $attendance = TechnicianAttendance::where('user_id', Auth::id())->findOrFail($id);
            $currentUser = Auth::user();

            $rulesCheck = $this->attendanceService->checkClockOutRules($currentUser, $attendance);
            if ($rulesCheck) {
                return back()->withErrors(['message' => $rulesCheck['error']]);
            }

            $photoMaxKb = $this->attendanceService->resolveAttendancePhotoMaxKb();
            $photoRequired = $this->attendanceService->isAttendancePhotoRequired();
            $photoRule = $photoRequired ? 'required' : 'nullable';

            $request->validate([
                'photo' => $photoRule . '|image|max:' . $photoMaxKb,
                'latitude' => 'nullable',
                'longitude' => 'nullable',
            ], [
                'photo.max' => __('Ukuran foto terlalu besar. Maksimal :max KB.', ['max' => $photoMaxKb]),
                'photo.required' => __('Foto selfie wajib diunggah untuk absensi.'),
            ]);

            if (!$request->latitude || !$request->longitude) {
                if (!$request->hasFile('photo')) {
                    return back()->withErrors(['message' => __('GPS tidak terdeteksi. Silakan ambil foto sebagai bukti kehadiran.')]);
                }
            }

            $deviceFingerprint = $this->attendanceService->resolveAttendanceDeviceFingerprint($request, $currentUser);
            $currentUserAgent = mb_substr((string)$request->userAgent(), 0, 255);
            if (!$currentUser?->employee?->attendance_device_hash || (string)$currentUser?->employee?->attendance_device_hash !== $deviceFingerprint) {
                $currentUser?->employee?->forceFill([
                    'attendance_device_hash' => $deviceFingerprint,
                    'attendance_device_locked_at' => now(),
                ])?->save();
            }

            $officeLat = Setting::getValue('attendance_office_lat');
            $officeLng = Setting::getValue('attendance_office_lng');
            $radius = Setting::getValue('attendance_radius', 100);

            if ($officeLat && $officeLng && $request->latitude && $request->longitude) {
                $distance = $this->attendanceService->calculateDistance($request->latitude, $request->longitude, $officeLat, $officeLng);
                if ($distance > $radius) {
                    return back()->withErrors(['message' => __('You are too far from the office. Distance: :dist m. Max: :max m.', ['dist' => round($distance), 'max' => $radius])]);
                }
            }

            $path = $request->hasFile('photo')
                ? $request->file('photo')->store('attendance-photos', 'public')
                : null;

            $oldValues = $attendance->toArray();

            $attendance->update([
                'clock_out' => now(),
                'photo_clock_out' => $path,
                'lat_clock_out' => $request->latitude ?: null,
                'lng_clock_out' => $request->longitude ?: null,
                'device_fingerprint_clock_out' => $deviceFingerprint,
                'ip_clock_out' => (string)($request->ip() ?? ''),
                'user_agent_clock_out' => $currentUserAgent,
                'notes' => ($attendance->notes ?? '') . "\nClock Out Note: " . $request->notes,
            ]);

            \App\Models\AuditLog::log(
                'clock_out',
                $attendance,
                $oldValues,
                $attendance->toArray(),
                'Check-out absensi untuk ' . (Auth::user()?->name ?? 'Unknown')
            );

            if ($currentUser) {
                SendClockOutNotificationJob::dispatch($currentUser, $attendance)->afterResponse();
            }

            return redirect()->route($this->attendanceService->attendanceRedirectRoute($request))->with('success', __('Clock Out successful!'));
        } catch (\Illuminate\Validation\ValidationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            Log::error('Attendance Update Fatal Error', [
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
                'trace' => $e->getTraceAsString(),
                'user_id' => Auth::id(),
            ]);
            return back()->withErrors(['message' => __('Terjadi kesalahan saat memproses absensi pulang: ') . $e->getMessage()]);
        }
    }

    public function destroy(TechnicianAttendance $attendance)
    {
        if (!$this->isAdminOrHrdManager()) {
            abort(403, 'Unauthorized');
        }

        $oldValues = $attendance->toArray();
        $userName = $attendance->user?->name ?? 'Unknown User';

        if ($attendance->photo_clock_in) {
            Storage::disk('public')->delete($attendance->photo_clock_in);
        }
        if ($attendance->photo_clock_out) {
            Storage::disk('public')->delete($attendance->photo_clock_out);
        }
        $attendance->delete();

        \App\Models\AuditLog::log(
            'delete',
            null,
            $oldValues,
            [],
            'Menghapus absensi untuk ' . $userName . ' oleh ' . (Auth::user()?->name ?? 'Unknown')
        );

        return back()->with('success', __('Attendance record deleted.'));
    }

    public function bulkDestroy(Request $request)
    {
        if (!$this->isAdminOrHrdManager()) {
            abort(403, 'Unauthorized');
        }

        $request->validate([
            'ids' => 'required|array',
            'ids.*' => 'integer|exists:technician_attendances,id',
        ]);

        $attendances = TechnicianAttendance::whereIn('id', $request->ids)->get();

        foreach ($attendances as $attendance) {
            if ($attendance->photo_clock_in) {
                Storage::disk('public')->delete($attendance->photo_clock_in);
            }
            if ($attendance->photo_clock_out) {
                Storage::disk('public')->delete($attendance->photo_clock_out);
            }
            $attendance->delete();
        }

        return back()->with('success', __('Selected attendance records deleted.'));
    }
}
