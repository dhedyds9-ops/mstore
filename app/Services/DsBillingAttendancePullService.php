<?php

namespace App\Services;

use App\Models\Employee;
use App\Models\Role;
use App\Models\TechnicianAttendance;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class DsBillingAttendancePullService
{
    /**
     * Peta alias nama panggilan karyawan antara dsBilling dan MStore.
     */
    private const NAME_ALIASES = [
        ['fajar', 'fajar lusio muslim', 'bombom'],
        ['ripky', 'rifki', 'rifky'],
        ['irpan', 'irfan', 'irpan candra kurniawan', 'gundul'],
    ];

    /**
     * Tarik data absensi teknisi dari dsBilling (mstore.mstore.id) dan simpan ke database MStore.
     */
    public function pullFromDsBilling(
        ?string $date = null,
        ?string $startDate = null,
        ?string $endDate = null,
        ?array $employeeFilter = null
    ): array {
        $start = $startDate ? Carbon::parse($startDate)->toDateString() : null;
        $end = $endDate ? Carbon::parse($endDate)->toDateString() : null;

        if ($start && ! $end) {
            $end = $start;
        } elseif ($end && ! $start) {
            $start = $end;
        }

        if ($start && $end && $start > $end) {
            [$start, $end] = [$end, $start];
        }

        $targetDate = null;
        if (! $start && ! $end) {
            $targetDate = $date ? Carbon::parse($date)->toDateString() : now()->toDateString();
        }

        $periodLabel = $this->formatPeriodLabel($targetDate, $start, $end);
        $pullUrl = $this->resolvePullUrl();
        $apiToken = $this->resolveApiToken();

        $params = array_filter([
            'date' => $targetDate,
            'start_date' => $start,
            'end_date' => $end,
            'token' => $apiToken,
            'sync_token' => $apiToken,
        ]);

        try {
            $response = Http::timeout(30)
                ->withHeaders($this->buildHeaders($apiToken))
                ->get($pullUrl, $params);

            if (! $response->successful()) {
                $status = $response->status();
                $body = $response->json();
                $errMsg = is_array($body) ? ($body['message'] ?? $response->body()) : ($response->body() ?: 'Gagal menghubungkan ke server dsBilling');

                Log::error('Failed to pull attendance from dsBilling', [
                    'url' => $pullUrl,
                    'status' => $status,
                    'response' => $body,
                ]);

                return [
                    'success' => false,
                    'message' => "Gagal menarik data dari dsBilling (HTTP {$status}): {$errMsg}",
                    'synced_count' => 0,
                ];
            }

            $records = $response->json('records') ?? [];

            // Filter berdasarkan karyawan jika dipilih
            if (! empty($employeeFilter) && is_array($records)) {
                $records = array_values(array_filter(
                    $records,
                    fn (array $item) => $this->recordMatchesEmployeeFilter($item, $employeeFilter)
                ));
            }

            $employeeLabel = trim((string) ($employeeFilter['display_name'] ?? $employeeFilter['full_name'] ?? $employeeFilter['name'] ?? ''));

            if (empty($records)) {
                $who = $employeeLabel !== '' ? " untuk karyawan {$employeeLabel}" : '';

                return [
                    'success' => true,
                    'message' => "Tidak ada data absensi di dsBilling{$who} pada {$periodLabel}.",
                    'synced_count' => 0,
                    'created_count' => 0,
                    'updated_count' => 0,
                    'skipped_count' => 0,
                    'synced_user_ids' => [],
                ];
            }

            $createdCount = 0;
            $updatedCount = 0;
            $skippedCount = 0;
            $syncedUserIds = [];
            $lastError = null;

            foreach ($records as $item) {
                try {
                    $res = $this->saveAttendanceRecord($item);
                    if (! empty($res['user']->id)) {
                        $syncedUserIds[$res['user']->id] = true;
                    }
                    if ($res['status'] === 'created') {
                        $createdCount++;
                    } elseif ($res['status'] === 'updated') {
                        $updatedCount++;
                    } else {
                        $skippedCount++;
                    }
                } catch (\Throwable $e) {
                    $skippedCount++;
                    $lastError = $e->getMessage();
                    Log::warning('Error saving pulled attendance record in MStore', [
                        'record' => $item,
                        'error' => $e->getMessage(),
                    ]);
                }
            }

            $total = $createdCount + $updatedCount;
            $who = $employeeLabel !== '' ? " ({$employeeLabel})" : '';

            if ($total === 0 && $skippedCount > 0) {
                return [
                    'success' => false,
                    'message' => "Ditemukan {$skippedCount} data absensi{$who} pada {$periodLabel}, namun gagal disimpan: " . ($lastError ?: 'kesalahan penyimpanan database.'),
                    'synced_count' => 0,
                    'created_count' => 0,
                    'updated_count' => 0,
                    'skipped_count' => $skippedCount,
                    'synced_user_ids' => [],
                ];
            }

            $detailMsg = "Berhasil menarik {$total} data absensi{$who} dari dsBilling pada {$periodLabel} ({$createdCount} baru, {$updatedCount} diperbarui"
                . ($skippedCount > 0 ? ", {$skippedCount} dilewati" : '') . ').';

            return [
                'success' => true,
                'message' => $detailMsg,
                'synced_count' => $total,
                'created_count' => $createdCount,
                'updated_count' => $updatedCount,
                'skipped_count' => $skippedCount,
                'synced_user_ids' => array_keys($syncedUserIds),
            ];
        } catch (\Throwable $e) {
            Log::error('Exception while pulling attendance from dsBilling', [
                'url' => $pullUrl,
                'error' => $e->getMessage(),
            ]);

            return [
                'success' => false,
                'message' => 'Terjadi kesalahan koneksi ke server dsBilling: ' . $e->getMessage(),
                'synced_count' => 0,
            ];
        }
    }

    /**
     * Ambil daftar karyawan unik dari riwayat absensi dsBilling 30 hari terakhir (untuk dropdown pilihan).
     */
    public function fetchDsBillingEmployees(): array
    {
        return Cache::remember('dsbilling_attendance_employees_v1', 300, function () {
            try {
                $apiToken = $this->resolveApiToken();
                $response = Http::timeout(10)
                    ->withHeaders($this->buildHeaders($apiToken))
                    ->get($this->resolvePullUrl(), [
                        'start_date' => now()->subDays(30)->toDateString(),
                        'end_date' => now()->toDateString(),
                        'token' => $apiToken,
                        'sync_token' => $apiToken,
                    ]);

                if (! $response->successful()) {
                    return [];
                }

                $records = $response->json('records') ?? [];
                $unique = [];
                foreach ($records as $item) {
                    $name = trim((string) ($item['name'] ?? ''));
                    $nik = trim((string) ($item['nik'] ?? ''));
                    $email = strtolower(trim((string) ($item['email'] ?? '')));
                    $phone = trim((string) ($item['phone'] ?? ''));

                    if ($name === '' && $nik === '') {
                        continue;
                    }

                    $key = $email !== '' ? 'e:' . $email : ($nik !== '' ? 'n:' . $nik : 'nm:' . strtolower($name));
                    if (! isset($unique[$key])) {
                        $unique[$key] = [
                            'name' => $name,
                            'nik' => $nik,
                            'email' => $email,
                            'phone' => $phone,
                        ];
                    }
                }

                usort($unique, fn ($a, $b) => strcasecmp($a['name'], $b['name']));

                return array_values($unique);
            } catch (\Throwable $e) {
                Log::debug('Unable to fetch dsBilling employees list', ['error' => $e->getMessage()]);

                return [];
            }
        });
    }

    /**
     * Simpan / perbarui satu record absensi ke tabel technician_attendances di MStore.
     */
    public function saveAttendanceRecord(array $payload): array
    {
        $cleanNik = ! empty($payload['nik']) ? trim((string) $payload['nik']) : null;
        $cleanName = ! empty($payload['name']) ? trim((string) $payload['name']) : null;
        $cleanEmail = ! empty($payload['email']) ? strtolower(trim((string) $payload['email'])) : null;
        $cleanPhone = ! empty($payload['phone']) ? trim((string) $payload['phone']) : null;

        // 1. Resolusi Karyawan & Akun User di MStore (termasuk soft-deleted agar tidak bentrok unique index)
        $employee = $this->findEmployeeByIdentity($cleanNik, $cleanName, $cleanEmail, $cleanPhone);
        if ($employee && $employee->trashed()) {
            $employee->restore();
        }

        // Cari User terkait
        $user = $employee?->user;
        if (! $user) {
            $user = $this->findUserByIdentity($cleanName, $cleanEmail, $cleanPhone);
        }

        // Jika User belum ada, buatkan User otomatis
        if (! $user) {
            $displayName = $cleanName ?: ($employee?->full_name ?: 'Karyawan ' . ($cleanNik ?: rand(100, 999)));
            $userEmail = $this->resolveUniqueUserEmail($cleanEmail ?: $employee?->email, $displayName);
            $userPhone = $cleanPhone ?: ($employee?->phone ?: '');

            $role = Role::whereIn('name', ['field-technician', 'technician', 'wash-operator', 'operator', 'staff'])->first();

            $user = User::create([
                'name' => $displayName,
                'email' => $userEmail,
                'phone' => $userPhone,
                'username' => User::generateUniqueUsername($displayName, $userEmail),
                'password' => Hash::make('Password123!'),
                'role_id' => $role?->id,
                'is_active' => true,
            ]);
        } elseif (empty($user->role_id)) {
            $defaultRole = Role::whereIn('name', ['field-technician', 'technician', 'wash-operator'])->first();
            if ($defaultRole) {
                $user->role_id = $defaultRole->id;
                $user->saveQuietly();
            }
        }

        // Jika Employee belum tercatat untuk user ini, cari by user_id atau buat baru
        if (! $employee) {
            $employee = Employee::withTrashed()->where('user_id', $user->id)->first();
            if ($employee && $employee->trashed()) {
                Employee::withoutEvents(fn () => $employee->restore());
            }
        }

        if (! $employee) {
            $safeNik = $this->resolveUniqueEmployeeNik($cleanNik);
            $user->loadMissing('role');
            $position = trim((string) ($user->job_title ?? '')) ?: ($user->role?->label ?: 'Teknisi Lapangan');
            $department = $user->role
                ? app(\App\Services\EmployeeSyncService::class)->departmentFromRole($user->role->name)
                : 'Teknis & Jaringan';

            $employee = Employee::withoutEvents(function () use ($safeNik, $user, $position, $department) {
                return Employee::create([
                    'nik' => $safeNik,
                    'full_name' => $user->name,
                    'position' => $position,
                    'department' => $department,
                    'employment_status' => 'Tetap',
                    'is_attendance_required' => ! $user->isSuperAdmin(),
                    'join_date' => now(),
                    'email' => $user->email,
                    'phone' => $user->phone,
                    'user_id' => $user->id,
                ]);
            });
        } else {
            if ($cleanNik && ! str_starts_with($cleanNik, 'AUTO-') && ($employee->nik !== $cleanNik || str_starts_with((string) $employee->nik, 'AUTO-'))) {
                $nikTaken = Employee::withTrashed()
                    ->where('nik', $cleanNik)
                    ->where('id', '!=', $employee->id)
                    ->exists();
                if (! $nikTaken) {
                    $employee->nik = $cleanNik;
                }
            }
            if (empty($employee->user_id)) {
                $userLinked = Employee::withTrashed()
                    ->where('user_id', $user->id)
                    ->where('id', '!=', $employee->id)
                    ->exists();
                if (! $userLinked) {
                    $employee->user_id = $user->id;
                }
            }
            if ($employee->isDirty()) {
                $employee->saveQuietly();
            }
        }

        // 2. Upsert ke tabel technician_attendances
        $workDate = Carbon::parse($payload['work_date'] ?? now()->toDateString())->toDateString();
        $attendance = TechnicianAttendance::where('user_id', $user->id)
            ->where(function ($q) use ($workDate) {
                $q->whereDate('work_date', $workDate)
                    ->orWhere(function ($sub) use ($workDate) {
                        $sub->whereNull('work_date')->whereDate('clock_in', $workDate);
                    });
            })
            ->first();

        $isNew = false;
        if (! $attendance) {
            $attendance = new TechnicianAttendance();
            $attendance->user_id = $user->id;
            $attendance->work_date = $workDate;
            $attendance->generated_type = 'manual';
            $isNew = true;
        } elseif (empty($attendance->work_date)) {
            $attendance->work_date = $workDate;
        }

        // Set / Update Jam Masuk
        if (! empty($payload['clock_in'])) {
            $attendance->clock_in = Carbon::parse($payload['clock_in']);
        } elseif (empty($attendance->clock_in)) {
            $attendance->clock_in = Carbon::parse($workDate . ' 08:00:00');
        }

        // Set / Update Jam Pulang
        if (! empty($payload['clock_out'])) {
            $attendance->clock_out = Carbon::parse($payload['clock_out']);
        }

        // Koordinat Lokasi
        if (isset($payload['lat_clock_in']) && $payload['lat_clock_in'] !== null) {
            $attendance->lat_clock_in = (float) $payload['lat_clock_in'];
        }
        if (isset($payload['lng_clock_in']) && $payload['lng_clock_in'] !== null) {
            $attendance->lng_clock_in = (float) $payload['lng_clock_in'];
        }
        if (isset($payload['lat_clock_out']) && $payload['lat_clock_out'] !== null) {
            $attendance->lat_clock_out = (float) $payload['lat_clock_out'];
        }
        if (isset($payload['lng_clock_out']) && $payload['lng_clock_out'] !== null) {
            $attendance->lng_clock_out = (float) $payload['lng_clock_out'];
        }

        // Status Kehadiran (normalisasi aman terhadap boot validation)
        $attendance->status = $this->normalizeAttendanceStatus(
            $payload['status'] ?? null,
            $attendance->status ?? 'present'
        );

        // Catatan
        $sourceNote = 'Absen via dsBilling';
        $extraNote = ! empty($payload['notes']) ? ' | ' . trim((string) $payload['notes']) : '';
        $attendance->notes = $sourceNote . $extraNote;

        $attendance->save();

        return [
            'success' => true,
            'status' => $isNew ? 'created' : 'updated',
            'attendance' => $attendance,
            'user' => $user,
        ];
    }

    private function resolvePullUrl(): string
    {
        $pullUrl = config('services.dsbilling.attendance_pull_url');
        if (! empty($pullUrl)) {
            return (string) $pullUrl;
        }

        $baseApiUrl = (string) config('services.dsbilling.url', env('DSBILLING_API_URL', 'https://mstore.mstore.id/api/v1/employees/sync'));
        $parsed = parse_url($baseApiUrl);
        $scheme = $parsed['scheme'] ?? 'https';
        $host = $parsed['host'] ?? 'mstore.mstore.id';
        $port = isset($parsed['port']) ? ':' . $parsed['port'] : '';

        return "{$scheme}://{$host}{$port}/api/v1/attendance/pull";
    }

    private function resolveApiToken(): string
    {
        $apiToken = trim((string) (
            config('services.dsbilling.token')
            ?: env('DSBILLING_API_TOKEN')
            ?: env('MSTORE_SYNC_TOKEN')
            ?: 'mstore-sync-secret-2026'
        ));

        if ($apiToken === '' || $apiToken === 'mstore') {
            return 'mstore-sync-secret-2026';
        }

        return $apiToken;
    }

    private function buildHeaders(string $apiToken): array
    {
        return [
            'X-DSBILLING-TOKEN' => $apiToken,
            'X-MSTORE-TOKEN' => $apiToken,
            'X-Tenant' => 'mstore',
            'X-Forwarded-Host' => 'mstore.mstore.id',
            'Authorization' => 'Bearer ' . $apiToken,
            'Accept' => 'application/json',
        ];
    }

    private function formatPeriodLabel(?string $targetDate, ?string $start, ?string $end): string
    {
        if ($start && $end) {
            $startFmt = Carbon::parse($start)->translatedFormat('d M Y');
            $endFmt = Carbon::parse($end)->translatedFormat('d M Y');

            return $start === $end
                ? "tanggal {$startFmt}"
                : "periode {$startFmt} s/d {$endFmt}";
        }

        return 'tanggal ' . Carbon::parse($targetDate ?: now()->toDateString())->translatedFormat('d M Y');
    }

    private function recordMatchesEmployeeFilter(array $record, array $filter): bool
    {
        $recNik = trim((string) ($record['nik'] ?? ''));
        $recName = strtolower(trim((string) ($record['name'] ?? '')));
        $recEmail = strtolower(trim((string) ($record['email'] ?? '')));
        $recPhoneDigits = preg_replace('/\D+/', '', (string) ($record['phone'] ?? ''));

        $fNik = trim((string) ($filter['nik'] ?? ''));
        if ($fNik !== '' && ! str_starts_with($fNik, 'AUTO-') && $recNik !== '' && $fNik === $recNik) {
            return true;
        }

        $fEmail = strtolower(trim((string) ($filter['email'] ?? '')));
        if ($fEmail !== '' && $recEmail !== '' && $fEmail === $recEmail) {
            return true;
        }

        $fPhoneDigits = preg_replace('/\D+/', '', (string) ($filter['phone'] ?? ''));
        if (strlen($fPhoneDigits) >= 8 && strlen($recPhoneDigits) >= 8) {
            if (substr($fPhoneDigits, -8) === substr($recPhoneDigits, -8)) {
                return true;
            }
        }

        $candidateNames = array_filter([
            strtolower(trim((string) ($filter['dsbilling_name'] ?? ''))),
            strtolower(trim((string) ($filter['full_name'] ?? ''))),
            strtolower(trim((string) ($filter['name'] ?? ''))),
        ]);

        if ($recName !== '' && ! empty($candidateNames)) {
            foreach ($candidateNames as $cand) {
                if ($cand === $recName || $this->namesMatchWithAlias($cand, $recName)) {
                    return true;
                }
            }
        }

        return false;
    }

    private function namesMatchWithAlias(string $nameA, string $nameB): bool
    {
        if ($nameA === $nameB) {
            return true;
        }

        foreach (self::NAME_ALIASES as $group) {
            $matchA = false;
            $matchB = false;
            foreach ($group as $alias) {
                if (str_contains($nameA, $alias) || $nameA === $alias) {
                    $matchA = true;
                }
                if (str_contains($nameB, $alias) || $nameB === $alias) {
                    $matchB = true;
                }
            }
            if ($matchA && $matchB) {
                return true;
            }
        }

        return false;
    }

    private function findEmployeeByIdentity(?string $nik, ?string $name, ?string $email, ?string $phone): ?Employee
    {
        if ($nik && ! str_starts_with($nik, 'AUTO-')) {
            $emp = Employee::withTrashed()->where('nik', $nik)->first();
            if ($emp) {
                return $emp;
            }
        }

        if ($email) {
            $emp = Employee::withTrashed()->whereRaw('LOWER(TRIM(email)) = ?', [$email])->first();
            if ($emp) {
                return $emp;
            }
        }

        if ($name) {
            $nameLower = strtolower($name);
            $emp = Employee::withTrashed()->whereRaw('LOWER(TRIM(full_name)) = ?', [$nameLower])->first();
            if ($emp) {
                return $emp;
            }

            foreach (self::NAME_ALIASES as $group) {
                if (in_array($nameLower, $group, true) || collect($group)->contains(fn ($a) => str_contains($nameLower, $a))) {
                    $emp = Employee::withTrashed()
                        ->where(function ($q) use ($group) {
                            foreach ($group as $alias) {
                                $q->orWhereRaw('LOWER(full_name) LIKE ?', ['%' . $alias . '%']);
                            }
                        })
                        ->first();
                    if ($emp) {
                        return $emp;
                    }
                }
            }
        }

        if ($phone) {
            $digits = preg_replace('/\D+/', '', $phone);
            if (strlen($digits) >= 8) {
                return Employee::withTrashed()
                    ->where('phone', 'like', '%' . substr($digits, -8))
                    ->first();
            }
        }

        return null;
    }

    private function findUserByIdentity(?string $name, ?string $email, ?string $phone): ?User
    {
        if ($email) {
            $user = User::whereRaw('LOWER(TRIM(email)) = ?', [$email])->first();
            if ($user) {
                return $user;
            }
        }

        if ($phone) {
            $digits = preg_replace('/\D+/', '', $phone);
            $user = User::where('phone', $phone)
                ->when(strlen($digits) >= 8, fn ($q) => $q->orWhere('phone', 'like', '%' . substr($digits, -8)))
                ->first();
            if ($user) {
                return $user;
            }
        }

        if ($name) {
            $nameLower = strtolower($name);
            $user = User::whereRaw('LOWER(TRIM(name)) = ?', [$nameLower])->first();
            if ($user) {
                return $user;
            }

            foreach (self::NAME_ALIASES as $group) {
                if (in_array($nameLower, $group, true) || collect($group)->contains(fn ($a) => str_contains($nameLower, $a))) {
                    $user = User::where(function ($q) use ($group) {
                        foreach ($group as $alias) {
                            $q->orWhereRaw('LOWER(name) LIKE ?', ['%' . $alias . '%']);
                        }
                    })->first();
                    if ($user) {
                        return $user;
                    }
                }
            }
        }

        return null;
    }

    private function resolveUniqueUserEmail(?string $preferredEmail, string $displayName): string
    {
        $candidate = $preferredEmail ? strtolower(trim($preferredEmail)) : '';
        if ($candidate !== '' && ! User::where('email', $candidate)->exists()) {
            return $candidate;
        }

        $base = strtolower(preg_replace('/[^a-zA-Z0-9]/', '', $displayName)) ?: 'karyawan';
        $idx = 1;
        do {
            $generated = $base . ($idx > 1 ? '_' . $idx : '') . '@mstore.local';
            $idx++;
        } while (User::where('email', $generated)->exists());

        return $generated;
    }

    private function resolveUniqueEmployeeNik(?string $preferredNik): string
    {
        if ($preferredNik && ! str_starts_with($preferredNik, 'AUTO-')) {
            if (! Employee::withTrashed()->where('nik', $preferredNik)->exists()) {
                return $preferredNik;
            }
        }

        do {
            $generated = 'AUTO-' . date('Ymd') . '-' . rand(100, 9999);
        } while (Employee::withTrashed()->where('nik', $generated)->exists());

        return $generated;
    }

    private function normalizeAttendanceStatus(?string $status, string $fallback = 'present'): string
    {
        $raw = strtolower(trim((string) $status));
        $map = [
            'hadir' => 'present',
            'terlambat' => 'late',
            'cuti' => 'leave',
            'izin' => 'permit',
            'sakit' => 'sick',
            'alpha' => 'alpha',
            'off' => 'off',
            'libur' => 'off',
        ];

        $normalized = $map[$raw] ?? $raw;
        $validStatuses = ['present', 'late', 'leave', 'permit', 'sick', 'alpha', 'off'];

        return in_array($normalized, $validStatuses, true) ? $normalized : $fallback;
    }
}
